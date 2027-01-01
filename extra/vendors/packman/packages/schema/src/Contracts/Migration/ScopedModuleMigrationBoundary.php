<?php

declare(strict_types=1);

namespace Packman\Schema\Contracts\Migration;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Schema\Data\Migration\ModuleMigrationTarget;
use Packman\Schema\Enums\SchemaScope;

/** Resolves the ownership journal and any prerequisite for one logical scope. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ScopedModuleMigrationBoundary extends ModuleMigrationBoundary
{
    public function forScope(SchemaScope $scope): ModuleMigrationTarget;
}
