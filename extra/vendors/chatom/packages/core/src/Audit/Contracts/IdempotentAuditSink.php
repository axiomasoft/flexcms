<?php

declare(strict_types=1);

namespace Chatom\Audit\Contracts;

use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Enums\AuditAppendResult;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Atomic unique-ID append; equal canonical sanitized content replays, differing content throws AuditContentConflict.
 * Retain deduplication for at least the delivery redrive horizon. Resolve authorization through the configured
 * system destination, never the initiating actor's continuing membership. No credentials in records.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface IdempotentAuditSink
{
    public function append(AuditRecord $record, string $contentHash): AuditAppendResult;
}
