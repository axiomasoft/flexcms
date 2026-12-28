<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Schema;

use FlexCMS\Delivery\Schema\Contracts\VendorMigrationResolver;
use Illuminate\Contracts\Config\Repository;

final class CommerzMigrationResolver implements VendorMigrationResolver
{
    public function supports(string $extendsClass): bool
    {
        return $extendsClass === 'CommerzMigration';
    }

    public function resolveTableName(string $logical, Repository $config, bool $hasTablesFalse): string
    {
        $prefix = (string) $config->get('commerz.table_prefix', 'cmz_');

        return str_starts_with($logical, $prefix) ? $logical : $prefix.$logical;
    }
}
