<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Writer;

use FlexCMS\Kernel\Database\TransactionState;
use FlexCMS\Kernel\Events\EventEnvelope;
use FlexCMS\Outbox\Contracts\EventPublisherInterface;
use FlexCMS\Outbox\Contracts\OutboxPublishReceipt;
use Illuminate\Database\ConnectionInterface;

/**
 * Transactional outbox publisher persisting strictly to PostgreSQL without external transport signaling.
 */
final readonly class NullTransportPublisher implements EventPublisherInterface
{
    public function __construct(private OutboxWriter $writer) {}

    /**
     * @param  list<string>  $consumers
     */
    public function publish(ConnectionInterface $db, EventEnvelope $envelope, array $consumers = []): OutboxPublishReceipt
    {
        if (TransactionState::isOpen($db)) {
            return $this->writer->write($db, $envelope, $consumers);
        }

        /** @var OutboxPublishReceipt $receipt */
        $receipt = $db->transaction(
            fn (ConnectionInterface $tx): OutboxPublishReceipt => $this->writer->write($tx, $envelope, $consumers),
        );

        return $receipt;
    }
}
