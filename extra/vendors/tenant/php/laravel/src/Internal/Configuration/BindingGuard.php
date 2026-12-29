<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Configuration;

use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Tenant\Exceptions\TenantFailure;

/** @internal Freezes container bindings after boot so composition cannot be silently rebound. */
#[Internal]
final class BindingGuard
{
    public static function freeze(Application $app, string $abstract, object $instance): void
    {
        if ($app instanceof Container) {
            self::watchRebind($app, $abstract, $instance);
        }
    }

    private static function watchRebind(Container $container, string $abstract, object $instance): void
    {
        $container->rebinding($abstract, static function (Container $current, mixed $replacement) use ($abstract, $instance): void {
            if ($replacement === $instance) {
                return;
            }

            $current->instance($abstract, $instance);

            throw new TenantFailure('composition_frozen');
        });
    }
}
