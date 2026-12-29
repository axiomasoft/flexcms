<?php

declare(strict_types=1);

namespace Chatom\Audit;

use Chatom\Audit\Data\AuditId;
use Chatom\Audit\Data\AuditIntent;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Required first-party audit. Success promises local intent; a remote destination row is eventual. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface AuditIntents
{
    public function enabled(): bool;

    /** Requires the owning transaction. Invocation ID/time must be allocated outside transaction retries. */
    public function record(AuditIntent $intent): AuditId;
}
