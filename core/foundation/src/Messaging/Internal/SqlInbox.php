<?php

declare(strict_types=1);

namespace Flex\Foundation\Messaging\Internal;

use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Foundation\Laravel\ReferenceWrites;
use Flex\Foundation\Messaging\Contracts\Inbox;
use Flex\Foundation\Messaging\Contracts\MessageContractRegistry;
use Flex\Foundation\Messaging\Data\ConsumerId;
use Flex\Foundation\Messaging\Data\MessageEnvelope;
use Flex\Foundation\Messaging\Exceptions\InboxRefused;
use Flex\Foundation\Messaging\Support\MessageEnvelopeMapper;
use Flex\Outbox\Classic\ClassicOutboxDriver;
use Flex\Outbox\Classic\ClassicOutboxSchema;
use Illuminate\Database\ConnectionInterface;
use Override;
use Packman\Attributes\Internal;
use Psr\Clock\ClockInterface;

#[Internal]
final readonly class SqlInbox implements Inbox
{
    public function __construct(
        private CurrentWorkScope $current,
        private MessageContractRegistry $contracts,
        private ClockInterface $clock,
        private string $table = ClassicOutboxSchema::RECEIPTS_TABLE,
    ) {}

    #[Override]
    public function claim(ConnectionInterface $connection, ConsumerId $consumer, MessageEnvelope $message): bool
    {
        if ($connection->transactionLevel() < 1) {
            throw InboxRefused::outsideTransaction($consumer->name);
        }
        $this->current->assert(scope: $message->scope, connection: $connection);
        $contract = $this->contracts->get(name: $message->name, version: $message->contractVersion);

        if (! $contract->maxPiiClass->permits($message->piiClass)) {
            throw new InboxRefused('Message exceeds the registered PII class.');
        }
        $contract->validateFact($message);
        ReferenceWrites::enlist(connection: $connection, scope: $message->scope, producer: 'flexcms/foundation', kind: 'inbox', witness: ['package' => $contract->owner, 'subject' => $message->subjectData(), 'consumer' => $consumer->name]);

        $eventId = MessageEnvelopeMapper::toEventId($message->messageId);
        if ($this->table === ClassicOutboxSchema::RECEIPTS_TABLE) {
            return (new ClassicOutboxDriver)->recordReceipt($connection, $consumer->name, $eventId);
        }

        $affected = $connection->table($this->table)->insertOrIgnore([
            'consumer' => $consumer->name,
            'event_id' => $eventId,
            'received_at' => $this->clock->now(),
        ]);

        return $affected === 1;
    }
}
