<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Routing;

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Diagnostics\Enums\Severity;
use Illuminate\Routing\Router;
use Packman\Attributes\Internal;

#[Internal]
final class HttpRouteCacheDoctor
{
    /** @return list<DoctorFinding> */
    public static function findings(Router $router, RuntimeDefinitions $definitions): array
    {
        $fingerprint = HttpRoutePolicy::fingerprint($definitions);
        foreach ($router->getRoutes()->getRoutes() as $route) {
            if (HttpRoutePolicy::isContributed($router, $route)
                && (! is_string($route->getAction('chatom_group')) || $route->getAction('chatom_fingerprint') !== $fingerprint)) {
                return [new DoctorFinding('HTTP_ROUTE_CACHE_STALE', Severity::Error, 'DOC-CONFIG',
                    'Contributed routes lack ownership metadata or do not match effective config/definitions; affected routes refuse dispatch.',
                    'Rebuild config cache, chatom:optimize and route:cache, then restart long-running workers.')];
            }
        }

        return [];
    }
}
