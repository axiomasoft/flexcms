<?php

declare(strict_types=1);

namespace AzGuard\Contracts\Sources;

use AzGuard\Contracts\Catalog\PermissionCatalog;
use AzGuard\Panels\Panel;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Opt-in compile-time validation hook allowing a source to fail fast against the compiled panel catalog.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ValidatesCatalog extends Source
{
    public function validateCatalog(Panel $panel, PermissionCatalog $catalog): void;
}
