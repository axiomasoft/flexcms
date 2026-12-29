<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Facilities;

use Illuminate\Contracts\Container\Container;
use Illuminate\Session\SessionManager;
use Illuminate\Session\Store;
use Packman\Attributes\Internal;
use SessionHandlerInterface;
use Tenant\Exceptions\TenantFailure;

/** @internal Resolves an unwrapped native Laravel session handler from the current session configuration. */
#[Internal]
final class NativeSessionHandlerFactory
{
    public static function create(Container $app, string $driver): SessionHandlerInterface
    {
        $store = new SessionManager($app)->driver($driver);
        if (! $store instanceof Store) {
            throw new TenantFailure('facility_configuration');
        }

        return $store->getHandler();
    }
}
