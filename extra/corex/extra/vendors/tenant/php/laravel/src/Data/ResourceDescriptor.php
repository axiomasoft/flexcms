<?php

declare(strict_types=1);

namespace Tenant\Laravel\Data;

use InvalidArgumentException;
use Packman\Attributes\Api;
use Tenant\Laravel\Contracts\Facilities\ResourceScope;
use Tenant\Laravel\Internal\Database\DatabaseRoutePolicy;
use Tenant\Laravel\Internal\Facilities\ResourceScopeValidation;

/** Trusted host facet. Never decode this descriptor from a payload. */
#[Api(since: '1.0')]
final readonly class ResourceDescriptor implements ResourceScope
{
    /**
     * @param  array<string, mixed>  $route
     * @param  array<string, mixed>  $options
     */
    public function __construct(public array $route, public string $prefix, public string $durableRoot, public string $ephemeralRoot, public string $sessionRoot, public array $options = [])
    {
        if (($route['driver'] ?? null) !== 'pgsql') {
            throw new InvalidArgumentException('facility_configuration');
        }
        if (! DatabaseRoutePolicy::hasNonPersistentPdoOptions($route['options'] ?? null)
            || ! DatabaseRoutePolicy::hasNonPersistentPdoOptions($options['options'] ?? null)) {
            throw new InvalidArgumentException('facility_configuration');
        }
        DatabaseRoutePolicy::assertNoForbiddenRouteKeys($route);
        DatabaseRoutePolicy::assertNoForbiddenOptionKeys($options);
        DatabaseRoutePolicy::assertSafeConfigValues($route);
        DatabaseRoutePolicy::assertSafeConfigValues($options);
        ResourceScopeValidation::assertValid($prefix, $durableRoot, $ephemeralRoot, $sessionRoot);
    }
}
