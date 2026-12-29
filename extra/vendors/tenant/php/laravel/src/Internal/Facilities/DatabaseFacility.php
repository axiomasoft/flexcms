<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Facilities;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ConfigurationUrlParser;
use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Internal;
use RuntimeException;
use Tenant\Contracts\Runtime\Facility;
use Tenant\Contracts\Runtime\FrameState;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Contracts\Runtime\RestoreContext;
use Tenant\Data\Composition\CapabilityId;
use Tenant\Enums\ContextKind;
use Tenant\Exceptions\Context\UnsupportedProfile;
use Tenant\Laravel\Data\ResourceDescriptor;
use Tenant\Laravel\Enums\RuntimeProfile;
use Tenant\Laravel\Internal\Configuration\FrameworkConfig;
use Tenant\Laravel\Internal\Database\DatabaseRoutePolicy;
use Tenant\Laravel\Internal\Runtime\ActiveScopeResolver;

/** @internal URL/replica stripping and exact restoration, with frame-local state. */
#[Internal]
final readonly class DatabaseFacility implements Facility
{
    public function __construct(
        private DatabaseManager $databases,
        private FrameworkConfig $config,
        private string $central,
        private ?Container $app = null,
    ) {}

    public function prepare(PhaseContext $context, FrameState $state): void
    {
        if ($this->app !== null) {
            ActiveScopeResolver::clear($this->app);
        }
        $state->put('default', $this->databases->getDefaultConnection());
        $state->put('config', $this->config->get('database.connections.tenant'));
        $state->put('captured', true);
    }

    public function activate(PhaseContext $context, FrameState $state): void
    {
        if ($context->candidate()->kind !== ContextKind::Active) {
            $this->config->set('database.connections.tenant', ['driver' => 'tenant-guarded-pgsql']);
        } else {
            if ($context->candidate()->context?->profile->id !== RuntimeProfile::PgDatabase->value) {
                throw new UnsupportedProfile;
            }
            $facet = $context->require(self::databaseCapability());
            if (! $facet instanceof ResourceDescriptor) {
                throw new InvalidArgumentException('unsupported_capability');
            }
            $base = $this->config->map('database.connections.'.$this->central);
            if (isset($base['url'])) {
                $base = (new ConfigurationUrlParser)->parseConfiguration($base);
            }
            $this->config->set('database.connections.tenant', $this->tenantRoute($facet, $base));
            if ($this->app !== null) {
                ActiveScopeResolver::stage($this->app, $context->candidate(), $facet);
            }
        }
        DatabaseRoutePolicy::purgeTenantConnections($this->databases);
        // Default tenant IO must refuse even in Missing/Central; central callers name their port.
        $this->databases->setDefaultConnection('tenant');
    }

    public function restore(RestoreContext $context, FrameState $state): void
    {
        if ($this->app !== null) {
            ActiveScopeResolver::clear($this->app);
        }
        if ($state->get('captured') !== true) {
            return;
        }
        DatabaseRoutePolicy::purgeTenantConnections($this->databases);
        $this->config->set('database.connections.tenant', $state->get('config'));
        $default = $state->get('default');
        if (! is_string($default)) {
            throw new LogicException('Invalid database snapshot');
        }
        $this->databases->setDefaultConnection($default);
    }

    public function verify(RestoreContext $context, FrameState $state): void
    {
        if ($state->get('captured') === true && ($this->config->get('database.connections.tenant') !== $state->get('config') || $this->databases->getDefaultConnection() !== $state->get('default'))) {
            throw new RuntimeException('database restore mismatch');
        }
    }

    /**
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    private function tenantRoute(ResourceDescriptor $facet, array $base): array
    {
        DatabaseRoutePolicy::assertRouteCredentials($facet->route);
        DatabaseRoutePolicy::assertNoForbiddenRouteKeys($facet->route);

        $defaults = array_intersect_key($base, self::centralDefaultKeys());
        $route = array_diff_key(array_replace($defaults, $facet->route, $facet->options), self::strippedRoutingKeys());
        if (array_key_exists('options', $route) && ! DatabaseRoutePolicy::hasNonPersistentPdoOptions($route['options'])) {
            throw new InvalidArgumentException('facility_configuration');
        }
        DatabaseRoutePolicy::assertSafeConfigValues($route);
        $route['driver'] = 'tenant-guarded-pgsql';

        return $route;
    }

    private static function databaseCapability(): CapabilityId
    {
        /** @var ?CapabilityId $capability */
        static $capability = null;

        return $capability ??= new CapabilityId('tenant:database');
    }

    /** @return array<string, int> */
    private static function centralDefaultKeys(): array
    {
        /** @var array<string, int>|null $keys */
        static $keys = null;

        return $keys ??= array_flip(DatabaseRoutePolicy::CENTRAL_DEFAULTS);
    }

    /** @return array<string, int> */
    private static function strippedRoutingKeys(): array
    {
        /** @var array<string, int>|null $keys */
        static $keys = null;

        return $keys ??= array_flip(DatabaseRoutePolicy::STRIPPED_ROUTING_KEYS);
    }
}
