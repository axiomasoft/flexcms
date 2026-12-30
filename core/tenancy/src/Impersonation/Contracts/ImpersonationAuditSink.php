<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Impersonation\Contracts;

use FlexCMS\Tenancy\Impersonation\Data\ImpersonationAuditEvent;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ImpersonationAuditSink
{
    /** Throw when persistence or commit is uncertain. */
    public function record(ImpersonationAuditEvent $event): void;
}
