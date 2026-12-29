<?php

declare(strict_types=1);

namespace Packman\Schema;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Api;

/**
 * Evaluates whether package service providers should auto-register migrations with Laravel's migrator.
 */
#[Api(since: '1.0')]
final readonly class SchemaMigrationGuard
{
    public const string CONFIG_KEY = 'packman.schema.auto_load_migrations';

    public static function isEnabled(Repository $config): bool
    {
        return $config->get(self::CONFIG_KEY, true) === true;
    }

    public static function shouldAutoLoad(Container $app): bool
    {
        if (! $app->bound('config')) {
            return true;
        }

        $config = $app->make('config');

        return self::isEnabled($config);
    }
}
