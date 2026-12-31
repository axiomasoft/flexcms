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
use FlexCMS\Outbox\Classic\ClassicOutboxDriver;
use FlexCMS\Outbox\Classic\ClassicOutboxSchema;
use FlexCMS\Outbox\Contracts\EventPublisherInterface;
use Illuminate\Database\ConnectionInterface;
use Override;
use Packman\Attributes\Internal;
use Psr\Clock\ClockInterface;

#[Internal]
final readonly class SqlOutbox implements Outbox
{
    private EventPublisherInterface $publisher;

    public function __construct(
        private CurrentWorkScope $current,
        private StoredWorkIssuer $issuer,
        private MessageContractRegistry $contracts,
        private ClockInterface $clock,
        private DataScopeCodec $scopes,
        private TraceContextBridge $traces = new NullTraceContextBridge,
        private string $table = ClassicOutboxSchema::EVENTS_TABLE,
        ?EventPublisherInterface $publisher = null,
    ) {
        $this->publisher = $publisher ?? new ClassicOutboxDriver;
    }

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
        $digest = $message->digest();
        $this->issuer->issue(scope: $message->scope, owner: MessageEnvelope::PROOF_OWNER, reference: $digest);
        $metadata = $this->traces->inject(metadata: $message->metadata);
        JsonCloudEventCodec::assertMetadata($metadata);
        unset($this->clock, $this->scopes, $this->table);

        $envelope = MessageEnvelopeMapper::toEventEnvelope($message);
        $this->publisher->publish($connection, $envelope);
    }
}
