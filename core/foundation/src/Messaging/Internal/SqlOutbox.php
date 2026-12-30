<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Messaging\Internal;

use FlexCMS\Foundation\Context\Contracts\CurrentWorkScope;
use FlexCMS\Foundation\Context\Contracts\StoredWorkIssuer;
use FlexCMS\Foundation\Data\Contracts\DataScopeCodec;
use FlexCMS\Foundation\Foundation\Laravel\ReferenceWrites;
use FlexCMS\Foundation\Messaging\Contracts\MessageContractRegistry;
use FlexCMS\Foundation\Messaging\Contracts\Outbox;
use FlexCMS\Foundation\Messaging\Contracts\TraceContextBridge;
use FlexCMS\Foundation\Messaging\Data\MessageEnvelope;
use FlexCMS\Foundation\Messaging\Exceptions\OutboxRefused;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Override;
use Packman\Attributes\Internal;
use Psr\Clock\ClockInterface;

#[Internal]
final readonly class SqlOutbox implements Outbox
{
    public function __construct(
        private CurrentWorkScope $current,
        private StoredWorkIssuer $issuer,
        private MessageContractRegistry $contracts,
        private ClockInterface $clock,
        private DataScopeCodec $scopes,
        private TraceContextBridge $traces = new NullTraceContextBridge,
        private string $table = 'sys_outbox_messages',
    ) {}

    #[Override]
    public function append(ConnectionInterface $connection, MessageEnvelope $message): void
    {
        if ($connection->transactionLevel() < 1) {
            throw OutboxRefused::outsideTransaction($message->contract());
        }

        $this->current->assert(scope: $message->scope, connection: $connection);
        $contract = $this->contracts->get(name: $message->name, version: $message->contractVersion);

        if (! $contract->maxPiiClass->permits($message->piiClass)) {
            throw OutboxRefused::piiClassExceeded(
                contract: $contract->id(),
                declared: $contract->maxPiiClass->value,
                actual: $message->piiClass->value,
            );
        }

        $contract->validateFact($message);
        ReferenceWrites::enlist(connection: $connection, scope: $message->scope, producer: 'flexcms/foundation', kind: 'outbox', witness: ['package' => $contract->owner, 'subject' => $message->subjectData(), 'contract' => $contract->id()]);
        $key = [...MessageReceiptIdentity::logical($message->scope), 'source' => $message->source, 'message_id' => $message->messageId];
        $digest = $message->digest();
        $proof = $this->issuer->issue(scope: $message->scope, owner: MessageEnvelope::PROOF_OWNER, reference: $digest);
        $now = $this->clock->now();
        $metadata = $this->traces->inject(metadata: $message->metadata);

        JsonCloudEventCodec::assertMetadata($metadata);
        $rows = $connection->table($this->table)->insertOrIgnoreReturning([
            'id' => (string) Str::uuid7(), ...$key, ...MessageReceiptIdentity::fence($message->scope),
            'digest' => $digest, 'scope_seal' => $proof->seal,
            'name' => $message->name,
            'contract_version' => $message->contractVersion,
            'envelope_version' => $message->envelopeVersion,
            'subject' => json_encode($message->subjectData(), JSON_THROW_ON_ERROR),
            'correlation_id' => $message->correlationId,
            'causation_id' => $message->causationId,
            'pii_class' => $message->piiClass->value,
            'scope' => json_encode($this->scopes->encode($message->scope), JSON_THROW_ON_ERROR),
            'payload' => $message->payload->encode(),
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
            'occurred_at' => $message->occurredAt->format('Y-m-d H:i:s.uP'),
            'available_at' => $now,
            'status' => 'pending',
            'attempts' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['id'], array_keys($key));

        if ($rows->isEmpty() && $connection->table($this->table)->where($key)->value('digest') !== $digest) {
            throw new OutboxRefused('Conflicting immutable fact for this source and message identity.');
        }
    }
}
