<?php

declare(strict_types=1);

namespace FlexCMS\Access\Contracts;

use FlexCMS\Foundation\Context\Contracts\Principal;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** CoreX capability and record authorization for an active entity on AzGuard. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface AccessChecker
{
    /** Capability check: can the principal do $action on the active entity type at all. */
    public function allowed(Principal $p, string $entityKey, string $action): bool;

    public function canOnRecord(Principal $p, string $action, object $record): bool;
}
