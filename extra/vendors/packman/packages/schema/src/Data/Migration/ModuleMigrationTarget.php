<?php

declare(strict_types=1);

namespace Packman\Schema\Data\Migration;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Schema\Contracts\Migration\ModuleMigrationBoundary;

/**
 * An explicit platform prerequisite runs before the first owned migration
 * even if its timestamp sorts later. A null ID uses the host's schema settings.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class ModuleMigrationTarget
{
    public function __construct(
        public ModuleMigrationBoundary $boundary,
        public ?string $prerequisiteSetId = null,
    ) {}
}
