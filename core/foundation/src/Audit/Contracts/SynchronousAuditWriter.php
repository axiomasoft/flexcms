<?php

declare(strict_types=1);

namespace Flex\Foundation\Audit\Contracts;

use Flex\Foundation\Audit\Data\AuditEntry;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface SynchronousAuditWriter
{
    /** Persist and commit before returning; reject an ambient transaction. */
    public function record(AuditEntry $entry, string $connectionName): void;
}
