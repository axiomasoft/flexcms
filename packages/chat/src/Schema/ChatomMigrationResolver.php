<?php

declare(strict_types=1);

namespace FlexCMS\Chat\Schema;

use FlexCMS\Schema\Contracts\VendorMigrationResolver;
use Illuminate\Contracts\Config\Repository;

/**
 * VendorMigrationResolver adapter for Chatom\Schema\Migrations\StepMigration
 * (which does not extend PackmanMigration).
 */
final class ChatomMigrationResolver implements VendorMigrationResolver
{
    public function supports(string $extendsClass): bool
    {
        return $extendsClass === 'StepMigration';
    }

    public function resolveTableName(string $logical, Repository $config, bool $hasTablesFalse): string
    {
        $tableNames = $config->get('chatom.table_names', []);
        if (is_array($tableNames) && isset($tableNames[$logical]) && is_string($tableNames[$logical]) && $tableNames[$logical] !== '') {
            return $tableNames[$logical];
        }

        $configuredPrefix = $config->get('chatom.table_prefix', 'chatom_');
        $prefix = is_string($configuredPrefix) && $configuredPrefix !== '' ? $configuredPrefix : 'chatom_';
        if (! str_ends_with($prefix, '_')) {
            $prefix .= '_';
        }

        return str_starts_with($logical, $prefix) ? $logical : $prefix.$logical;
    }
}
