<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Http\Internal\Contract\PaginationQuery;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Exceptions\MessageTransitionException;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\DeleteMessageInput;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Enums\MessageTransitionCode;
use Chatom\Messages\Internal\Pipeline\PreloadedChannel;
use Chatom\Messages\Internal\Pipeline\SentMessageRow;
use Chatom\Messages\Internal\Reads\SnapshotMapper;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Operations\Internal\Data\MessageMutationResult;
use Chatom\Operations\Internal\Data\MessageSendResult;
use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Internal\Pipeline\OperationStarts;
use Chatom\Operations\Internal\Pipeline\ReceiptVerdict;
use Chatom\Operations\Internal\Services\ReceiptRetention;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\KeyShape;
use Chatom\Support\Internal\Values;
use Chatom\Telemetry\Enums\MetricOperation;
use Chatom\Telemetry\Enums\MetricOutcome;
use Chatom\Telemetry\Signals;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Packman\Attributes\Internal;
use Throwable;

/** Runs message commands and returns their domain results. */
#[Internal]
final readonly class MessageService
{
    public function __construct(
        private SpaceTransactions $transactions,
        private PaginationLimits $pagination,
        private OperationRunner $runner,
        private OperationStarts $starts,
        private ChannelRepository $channels,
        private MessageRepository $messages,
        private SpaceRegistry $spaces,
        private ReceiptRetention $retention,
        private Signals $signals,
        private PluginContributions $plugins,
        private CapturedMessageCleanup $cleanup,
        private ActorDirectory $actors,
    ) {}

    public function send(SendMessageInput $data, ?Channel $channel = null): Message
    {
        return $this->sendWithReceipt($data, $channel)->message;
    }

    public function sendWithReceipt(SendMessageInput $data, ?Channel $channel = null): MessageSendResult
    {
        $resolvedChannel = $channel instanceof Channel && Values::string($channel->getKey()) === $data->channelId
            ? $channel
            : $this->channels->find(id: $data->channelId, space: $data->space);

        try {
            $operation = $this->runner->run($this->starts->for(
                operation: 'message.send',
                space: $this->spaces->get($data->space ?? 'default'),
                actor: $data->sender,
                command: $data,
                channelType: $resolvedChannel?->type,
                facts: $resolvedChannel instanceof Channel ? [new PreloadedChannel($resolvedChannel)] : [],
            ));
        } catch (ReceiptConflictException $exception) {
            $this->signals->sendOutcome(operation: MetricOperation::MessageSend->value, outcome: MetricOutcome::Conflict->value);

            throw $exception;
        } catch (Throwable $exception) {
            $this->signals->sendOutcome(operation: MetricOperation::MessageSend->value, outcome: MetricOutcome::Rejected->value);

            throw $exception;
        }

        $verdict = $operation->get(ReceiptVerdict::class);
        $this->signals->sendOutcome(operation: MetricOperation::MessageSend->value, outcome: MetricOutcome::fromReceipt($verdict->code->value)->value);
        $normalized = $operation->command();
        assert($normalized instanceof SendMessageInput);

        return new MessageSendResult(
            message: $operation->get(SentMessageRow::class)->message,
            code: $verdict->code,
            data: $normalized,
        );
    }

    /**
     * Edit a message: re-validate the canonical `content` document and re-derive
     * the plaintext `body` through the SAME DocumentValidator + PlainTextRenderer
     * the send path uses, then update BOTH `content` and `body` (and optionally
     * extra data) atomically — so the canonical doc never desyncs from the derived
     * plaintext that search/notifications read. A plain-string edit is wrapped into
     * a single-paragraph document by EditMessageRequest (back-compat). Stamps
     * edited_at and fires MessageEdited.
     *
     * The same size/node bounds the send path applies hold here, because
     * the reused DocumentValidator enforces them inside validate().
     *
     * Extension child rows are RECONCILED to the edited document inside the same
     * transaction: new stateful instanceIds get a child row,
     * existing ones are refreshed, and a row whose instanceId no longer appears in
     * the document is DELETED — so an edit that removes an extension cleans up its
     * row. The per-node write reuses the SAME OperationNodeStates the send Project stage
     * (AttachNodes) drives, never a duplicate.
     *
     * @throws MessageRejectedException
     */
    public function edit(Message $message, EditMessageInput $data, Actor $actor): Message
    {
        $space = $this->spaces->get($this->spaceOf($message));
        $operation = $this->runner->run($this->starts->for(
            operation: 'message.edit', space: $space, actor: $actor,
            command: $data->forOperation($message, $actor, $space->getId()),
            channelType: $this->channels->find(id: Values::string($message->channel_id), space: $space->getId())?->type,
        ));
        $result = $operation->get(TransitionOutcome::class)->result;
        assert($result instanceof MessageMutationResult);

        return $this->finishMessageMutation(message: $message, result: $result);
    }

    /**
     * Soft-delete a message at the given scope (self-only vs everyone) and fire
     * MessageDeleted carrying the actor and scope so listeners fan out correctly.
     */
    public function delete(Message $message, Actor $actor, DeleteScope $scope, int $expectedRevision): void
    {
        $space = $this->spaces->get($this->spaceOf($message));
        $operation = $this->runner->run($this->starts->for(
            operation: 'message.delete', space: $space, actor: $actor,
            command: new DeleteMessageInput(messageId: Values::string($message->getKey()), channelId: Values::string($message->channel_id), space: $space->getId(), actor: $actor, scope: $scope, expectedRevision: $expectedRevision),
            channelType: $this->channels->find(id: Values::string($message->channel_id), space: $space->getId())?->type,
        ));
        $result = $operation->get(TransitionOutcome::class)->result;
        assert($result instanceof MessageMutationResult);
        $deleted = $this->finishMessageMutation($message, $result);
        $message->setRawAttributes($deleted->getAttributes(), true);
    }

    /**
     * Remove the message row. The receipt stays so the same key cannot create
     * another message. Replay is not_found; the body is not returned.
     */
    public function purge(Message $message): void
    {
        $space = $this->spaces->get($this->spaceOf($message));

        $messageId = Values::string($message->getKey());

        $this->transactions->run($space->spaceId(), function () use ($message, $space, $messageId): void {
            // Match send/edit/agent replies: channel, then message, then captured
            // deliveries and reply slots. Taking a reply message before its
            // channel can deadlock with an agent revising it under a delivery lease.
            try {
                $this->channels->lockChannelTransition(Values::string($message->channel_id), $space->getId());
            } catch (ChannelNotFoundException) {
                return;
            }
            // A concurrent edit must finish before captured payloads are enumerated. Otherwise its new outbox
            // snapshot can commit between cleanup and forceDelete and retain content after a successful purge.
            $current = $message->newQuery()->withTrashed()
                ->where($message->getKeyName(), KeyShape::bind($space->idStrategyKey(), $messageId))
                ->lockForUpdate()
                ->first();

            if (! $current instanceof Message) {
                return;
            }
            $members = $this->plugins->purgeSequence();
            $snapshot = SnapshotMapper::message($current->attributesToArray());

            // Every member vetoes before any member removes irreversible data (stored blobs).
            foreach ($members as $member) {
                if ($member->blocksPurge($space->spaceId(), $snapshot->id)) {
                    throw new MessageRejectedException(reason: RejectionCode::PurgeBlocked);
                }
            }

            $this->cleanup->purge($space->spaceId(), $snapshot);

            foreach ($members as $member) {
                $member->purge($space->spaceId(), $snapshot);
            }
            $this->retention->mark(
                space: $space,
                resourceType: 'message',
                resourceId: $messageId,
                retention: 'resource_purged',
            );
            $current->forceDelete();
        });
    }

    /**
     * Cursor-paginated channel history, newest first. The limit is
     * clamped to the configured maximum by the repository.
     *
     * @return CursorPaginator<int, Message>
     */
    public function history(Channel $channel, ?string $cursor = null, ?int $limit = null, ?Actor $viewer = null): CursorPaginator
    {
        $spaceId = $channel->chatomSpaceId();

        return $this->messages->getHistory(
            channelId: Values::string($channel->getKey()),
            cursor: $cursor,
            limit: $limit ?? PaginationQuery::limitsForSpace($this->pagination, $this->spaces->get($spaceId))->defaultLimit,
            space: $spaceId,
            viewer: $viewer instanceof Actor ? $this->actors->refOf($viewer) : null,
        );
    }

    /**
     * The space a message lives on, read from its discriminator column — the
     * 'default' space name when the column is null (the child-row write keys on the
     * concrete space name, mirroring AttachNodes).
     */
    private function spaceOf(Message $message): string
    {
        return $message->chatomSpaceId();
    }

    private function finishMessageMutation(Message $message, MessageMutationResult $result): Message
    {
        if ($result->code === MessageTransitionCode::StaleRevision
            || $result->code === MessageTransitionCode::InvalidIntent) {
            throw MessageTransitionException::fromOutcome(
                outcome: $result->code->value,
                message: 'Message ['.Values::string($message->getKey())."] transition was rejected [{$result->code->value}].",
            );
        }

        if (! $result->message instanceof Message) {
            throw MessageTransitionException::fromOutcome(
                outcome: MessageTransitionCode::InvalidIntent->value,
                message: 'Message ['.Values::string($message->getKey()).'] transition finished without a row.',
            );
        }

        return $result->message;
    }
}
