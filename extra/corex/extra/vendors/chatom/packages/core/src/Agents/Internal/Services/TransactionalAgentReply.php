<?php

declare(strict_types=1);

namespace Chatom\Agents\Internal\Services;

use Chatom\Agents\Contracts\DurableAgentReply;
use Chatom\Agents\Data\AgentInvocation;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\SendMessage;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryJson;
use Chatom\Outbox\Internal\DeliveryStorage;
use Chatom\Outbox\Internal\RelayTenant;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/** First successful transaction chooses content and result; later proposals are intentionally ignored. */
#[Internal]
final readonly class TransactionalAgentReply implements DurableAgentReply
{
    public function __construct(private AgentInvocation $invocation, private AgentReplyGuard $guard,
        private SpaceTransactions $transactions, private SpaceDefinitions $spaces, private Messages $messages) {}

    public function send(string $slot, MessageDocument $content): MessageId
    {
        return $this->create($slot, $content, 'send');
    }

    public function draft(string $slot, MessageDocument $content): MessageId
    {
        return $this->create($slot, $content, 'draft');
    }

    public function completed(string $slot): ?MessageId
    {
        $this->validateKey($slot);

        return $this->transactions->run($this->invocation->space, function () use ($slot): ?MessageId {
            $this->guard->fence();
            $row = $this->slot($slot)->where('state', 'committed')->first(['message_id']);

            return $row === null ? null : MessageId::from(Values::string($row->message_id));
        });
    }

    public function revise(string $slot, string $changeKey, MessageDocument $content): MessageId
    {
        $this->validateKey($slot);
        $this->validateKey($changeKey);

        return $this->transactions->run($this->invocation->space, function () use ($slot, $changeKey, $content): MessageId {
            $this->guard->lockAhead();
            $this->guard->fence();
            $row = $this->slot($slot)->lockForUpdate()->first();

            if ($row === null || $row->state !== 'committed' || $row->kind !== 'draft') {
                throw new AgentReplyException('AGENT_REPLY_DRAFT_REQUIRED');
            }
            $messageId = MessageId::from(Values::string($row->message_id));
            $change = $this->changes()->where('slot_id', $row->id)->where('change_key', $changeKey)->lockForUpdate()->first();

            if ($change !== null && $change->state === 'committed') {
                return $messageId;
            }
            $this->guard->lockReply($messageId->value);
            $this->guard->authorize();
            // Lock the message before comparing authored revision, including against host/manual edits.
            $current = $this->messages()->where('id', $messageId->value)->whereNull('deleted_at')->lockForUpdate()->first(['revision', 'status']);

            if ($current === null || Values::integer($current->revision) !== Values::integer($row->authored_revision)
                || in_array($current->status, ['pending', 'hidden'], true)) {
                throw new AgentReplyException('AGENT_REPLY_EDIT_CONFLICT');
            }
            $clock = $this->clock();

            if ($change === null) {
                $encoded = DeliveryJson::encode($content->toArray());
                $this->changes()->insertOrIgnore([
                    ...$this->key(), 'slot_id' => $row->id, 'change_key' => $changeKey,
                    'content' => $encoded, 'content_hash' => hash('sha256', $encoded),
                    'expected_revision' => $row->authored_revision, 'result_revision' => null,
                    'state' => 'pending', 'created_at' => $clock, 'updated_at' => $clock,
                ]);
                $change = $this->changes()->where('slot_id', $row->id)->where('change_key', $changeKey)->lockForUpdate()->sole();
            }

            if (Values::integer($change->expected_revision) !== Values::integer($row->authored_revision)) {
                throw new AgentReplyException('AGENT_REPLY_EDIT_CONFLICT');
            }
            $chosen = MessageDocument::fromArray(Values::record(json_decode(Values::string($change->content), true, flags: JSON_THROW_ON_ERROR)));
            $edited = $this->messages->edit(new EditMessage($messageId, $this->invocation->agent, $chosen,
                Values::integer($change->expected_revision), $this->invocation->space));
            $this->changes()->where('id', $change->id)->update([
                'state' => 'committed', 'result_revision' => $edited->revision, 'updated_at' => $this->clock(),
            ]);
            $this->slot($slot)->update(['authored_revision' => $edited->revision, 'updated_at' => $this->clock()]);
            $this->guard->fence();

            return $messageId;
        });
    }

    private function create(string $slot, MessageDocument $content, string $kind): MessageId
    {
        $this->validateKey($slot);

        return $this->transactions->run($this->invocation->space, function () use ($slot, $content, $kind): MessageId {
            $this->guard->lockAhead();
            $this->guard->fence();
            $row = $this->slot($slot)->lockForUpdate()->first();

            if ($row !== null && $row->state === 'committed') {
                return MessageId::from(Values::string($row->message_id));
            }
            $this->guard->authorize();

            if ($row === null) {
                $encoded = DeliveryJson::encode($content->toArray());
                $clock = $this->clock();
                $this->slots()->insertOrIgnore([
                    ...$this->key(), 'originating_space' => $this->invocation->space->value,
                    'tenant_fingerprint' => RelayTenant::fingerprint($this->invocation->tenant?->value),
                    'invocation_key' => $this->invocation->invocationKey, 'handler_version' => $this->invocation->handlerVersion,
                    'slot' => $slot, 'kind' => $kind, 'initial_content' => $encoded, 'initial_content_hash' => hash('sha256', $encoded),
                    'message_id' => null, 'authored_revision' => null, 'state' => 'pending', 'created_at' => $clock, 'updated_at' => $clock,
                ]);
                $row = $this->slot($slot)->lockForUpdate()->sole();

                if ($row->state === 'committed') {
                    return MessageId::from(Values::string($row->message_id));
                }
            }
            // Pending imported outcomes resume with persisted content, never a retry's new LLM response.
            $chosen = MessageDocument::fromArray(Values::record(json_decode(Values::string($row->initial_content), true, flags: JSON_THROW_ON_ERROR)));
            $clientKey = 'agent:'.hash('sha256', DeliveryJson::encode([
                'invocation' => $this->invocation->invocationKey, 'version' => $this->invocation->handlerVersion, 'slot' => $slot,
            ]));
            $result = $this->messages->send(new SendMessage(
                channel: $this->invocation->channel, sender: $this->invocation->agent, content: $chosen,
                space: $this->invocation->space, clientMessageId: $clientKey,
                extraData: ['chatom.agent.depth' => $this->invocation->depth + 1],
            ));
            $this->slot($slot)->update(['message_id' => $result->message->id->value, 'authored_revision' => $result->message->revision,
                'state' => 'committed', 'updated_at' => $this->clock()]);
            $this->guard->fence();

            return $result->message->id;
        });
    }

    private function slot(string $slot): Builder
    {
        return $this->slots()->where('originating_space', $this->invocation->space->value)
            ->where('tenant_fingerprint', RelayTenant::fingerprint($this->invocation->tenant?->value))
            ->where('invocation_key', $this->invocation->invocationKey)->where('handler_version', $this->invocation->handlerVersion)->where('slot', $slot);
    }

    private function slots(): Builder
    {
        return $this->connection()
            ->table(DeliveryStorage::owner($this->spaces, $this->invocation->space)->table('agent_reply_slots'));
    }

    private function changes(): Builder
    {
        return $this->connection()
            ->table(DeliveryStorage::owner($this->spaces, $this->invocation->space)->table('agent_reply_changes'));
    }

    private function messages(): Builder
    {
        return $this->connection()
            ->table(DeliveryStorage::owner($this->spaces, $this->invocation->space)->table('messages'));
    }

    private function connection(): Connection
    {
        return $this->transactions->connection($this->invocation->space);
    }

    /** @return array<string, string> */
    private function key(): array
    {
        return match (IdStrategy::from($this->spaces->get($this->invocation->space)->idStrategyKey())) {
            IdStrategy::Bigint => [], IdStrategy::Ulid => ['id' => (string) Str::ulid()], IdStrategy::Uuid7 => ['id' => (string) Str::uuid7()],
        };
    }

    private function clock(): Expression
    {
        return DeliveryClock::now($this->transactions->connection($this->invocation->space));
    }

    private function validateKey(string $key): void
    {
        if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,127}$/D', $key) !== 1) {
            throw new InvalidArgumentException('AGENT_REPLY_KEY_INVALID');
        }
    }
}
