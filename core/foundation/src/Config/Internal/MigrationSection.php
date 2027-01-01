<?php

declare(strict_types=1);

namespace Flex\Foundation\Config\Internal;

use Flex\Kernel\Console\ArtisanMigrationGuard;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

/** Leave Laravel configuration and Packman out of the low-level migration guard. */
final class MigrationSection implements ConfigSection
{
    public function key(): string
    {
        return 'kernel';
    }

    public function settingsClass(): string
    {
        return ArtisanMigrationGuard::class;
    }

    public function compile(ConfigReader $config): ArtisanMigrationGuard
    {
        return new ArtisanMigrationGuard(
            $config->nullableString('cell'),
            array_map(static fn (string $cell): string => strtolower(trim($cell)),
                $config->stringList('allowed_migrate_cells', ['central'])),
        );
    }
}
