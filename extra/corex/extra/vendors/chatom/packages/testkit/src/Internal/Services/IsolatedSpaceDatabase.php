<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Packman\Attributes\Internal;

/** Static entrypoints delegate to application-owned resources; no process-wide state. */
#[Internal]
final class IsolatedSpaceDatabase
{
    public static function register(string $name): void
    {
        self::resources()->register($name);
    }

    public static function ownsSqlite(string $name): bool
    {
        return self::resources()->ownsSqlite($name);
    }

    public static function forget(string $name): void
    {
        self::resources()->forget($name);
    }

    public static function tearDown(): void
    {
        self::resources()->tearDown();
    }

    private static function resources(): IsolatedSpaceResources
    {
        $app = app();

        // DefinitionsReset forgets bindings when config changes. Resource ownership
        // must survive those resets until the test explicitly tears down its DBs.
        if (! $app->bound(IsolatedSpaceResources::class)) {
            $app->instance(IsolatedSpaceResources::class, new IsolatedSpaceResources);
        }

        return $app->make(IsolatedSpaceResources::class);
    }
}
