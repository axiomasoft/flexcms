<?php

declare(strict_types=1);

namespace Flex\Chat\Schema;

use Flex\Chat\Data\ChatomTables;
use Flex\Schema\Contracts\VendorMigrationResolver;

final readonly class ChatomMigrationResolver implements VendorMigrationResolver
{
    public function __construct(private ChatomTables $tables) {}

    public function supports(string $extendsClass): bool
    {
        return $extendsClass === 'StepMigration';
    }

    public function resolveTableName(string $logical, bool $hasTablesFalse): string
    {
        if (isset($this->tables->names[$logical])) {
            return $this->tables->names[$logical];
        }

        $prefix = $this->tables->prefix;

        return str_starts_with($logical, $prefix) ? $logical : $prefix.$logical;
    }
}
