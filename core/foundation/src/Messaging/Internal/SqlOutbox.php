<?php

declare(strict_types=1);

namespace Flex\Foundation\Messaging\Internal;

use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\StoredWorkIssuer;
use Flex\Foundation\Data\Contracts\DataScopeCodec;
use Flex\Foundation\Foundation\Laravel\ReferenceWrites;
use Flex\Foundation\Messaging\Contracts\MessageContractRegistry;
use Flex\Foundation\Messaging\Contracts\Outbox;
use Flex\Foundation\Messaging\Contracts\TraceContextBridge;
use Flex\Foundation\Messaging\Data\MessageEnvelope;
use Flex\Foundation\Messaging\Exceptions\OutboxRefused;
use Flex\Foundation\Messaging\Support\MessageEnvelopeMapper;
use Flex\Outbox\Classic\ClassicOutboxDriver;
use Flex\Outbox\Contracts\EventPublisherInterface;
use Illuminate\Database\ConnectionInterface;
use Override;
use Packman\Attributes\Internal;

#[Internal]
final readonly class SqlOutbox implements Outbox
{
    private EventPublisherInterface $publisher;

    public function __construct(
        private CurrentWorkScope $current,
        private StoredWorkIssuer $issuer,
        private MessageContractRegistry $contracts,
        private DataScopeCodec $scopes,
        private TraceContextBridge $traces = new NullTraceContextBridge,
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
        $proof = $this->issuer->issue(scope: $message->scope, owner: MessageEnvelope::PROOF_OWNER, reference: $digest);
        $metadata = $this->traces->inject(metadata: $message->metadata);
        JsonCloudEventCodec::assertMetadata($metadata);

        $envelope = MessageEnvelopeMapper::toEventEnvelope(
            message: $message,
            metadata: $metadata,
            encodedScope: $this->scopes->encode($message->scope),
            seal: $proof->seal,
        );
        $this->publisher->publish($connection, $envelope);
    }
}
