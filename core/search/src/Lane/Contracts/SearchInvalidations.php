<?php

declare(strict_types=1);

namespace Flex\Search\Lane\Contracts;

use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Foundation\Data\Data\RecordRef;
use Flex\Foundation\Messaging\Data\MessageEnvelope;
use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface SearchInvalidations
{
    /** @param list<RecordRef> $records Apply on the open BrokerReceiver subscriber transaction. */
    public function apply(ConnectionInterface $writer, MessageEnvelope $event, EntityHandle $entity, array $records): void;
}
