<?php

declare(strict_types=1);

namespace Tenant\Postgres;

use InvalidArgumentException;
use Override;
use Packman\Attributes\Api;
use Tenant\Contracts\Verification\FacetAccessFactory;
use Tenant\Postgres\Data\Binding\PhysicalAccess;
use Tenant\Postgres\Data\Binding\SignedRouteDescriptor;
use Tenant\Postgres\Internal\Database\PostgresRoute;

/**
 * Converts a host route array and optional signed route metadata into a PhysicalAccess descriptor.
 */
#[Api(since: '1.0')]
final readonly class PhysicalAccessFactory implements FacetAccessFactory
{
    /**
     * @param  array<string, mixed>  $route
     * @param  array<string, mixed>  $options
     */
    #[Override]
    public function fromRoute(array $route, array $options = []): PhysicalAccess
    {
        if (! PostgresRoute::isDirect($route)
            || array_key_exists('server_options', $route)
            || PostgresRoute::hasPersistentPdo(['options' => $options['options'] ?? null])) {
            throw new InvalidArgumentException('PostgreSQL route must be direct and non-persistent.');
        }

        if (array_key_exists('options', $options) && $options['options'] !== null) {
            if (! is_array($options['options'])) {
                throw new InvalidArgumentException('Invalid PDO options in facet options.');
            }
            $routeOptions = is_array($route['options'] ?? null) ? $route['options'] : [];
            $route['options'] = array_replace($routeOptions, $options['options']);
        }

        $signedRoute = null;
        if (array_key_exists('signed_route', $options) && $options['signed_route'] !== null) {
            $raw = $options['signed_route'];
            if ($raw instanceof SignedRouteDescriptor) {
                $signedRoute = $raw;
            } elseif (is_array($raw)) {
                /** @var array<string, mixed> $raw */
                $signedRoute = SignedRouteDescriptor::fromArray($raw);
            } else {
                throw new InvalidArgumentException('Invalid signed_route option.');
            }
        }

        return new PhysicalAccess(PostgresRoute::enforceNonPersistent($route), $signedRoute);
    }
}
