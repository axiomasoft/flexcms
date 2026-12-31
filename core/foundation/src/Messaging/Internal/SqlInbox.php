<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Messaging\Internal;

use FlexCMS\Foundation\Context\Contracts\CurrentWorkScope;
use FlexCMS\Foundation\Foundation\Laravel\ReferenceWrites;
use FlexCMS\Foundation\Messaging\Contracts\Inbox;
use FlexCMS\Foundation\Messaging\Contracts\MessageContractRegistry;
use FlexCMS\Foundation\Messaging\Data\ConsumerId;
use FlexCMS\Foundation\Messaging\Data\MessageEnvelope;
use FlexCMS\Foundation\Messaging\Exceptions\InboxRefused;
use FlexCMS\Foundation\Messaging\Support\MessageEnvelopeMapper;
use FlexCMS\Outbox\Classic\ClassicOutboxDriver;
use FlexCMS\Outbox\Classic\ClassicOutboxSchema;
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
