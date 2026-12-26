<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema\Contracts;

use Illuminate\Contracts\Config\Repository;

/**
 * Allows optional vendor modules (e.g. commerce packages) to resolve physical
 * table prefixes for their migration base class without PlanSchema hardcoding them.
 */
interface VendorMigrationResolver
{
    public function supports(string $extendsClass): bool;

    public function resolveTableName(string $logical, Repository $config, bool $hasTablesFalse): string;
}
