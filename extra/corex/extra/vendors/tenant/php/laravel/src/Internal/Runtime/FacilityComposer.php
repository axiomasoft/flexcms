<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Runtime;

use Closure;
use Illuminate\Cache\CacheManager;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Session\SessionManager;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Tenant\Composition\CompiledComposition;
use Tenant\Composition\CompositionBuilder;
use Tenant\Data\Composition\CapabilityId;
use Tenant\Data\Composition\ParticipantDeclaration;
use Tenant\Data\Context\ProfileRef;
use Tenant\Enums\IsolationMode;
use Tenant\Enums\ParticipantStage;
use Tenant\Laravel\Configuration\TenantOptions;
use Tenant\Laravel\Enums\RuntimeProfile;
use Tenant\Laravel\Internal\Configuration\FrameworkConfig;
use Tenant\Laravel\Internal\Facilities\CacheFacility;
use Tenant\Laravel\Internal\Facilities\DatabaseFacility;
use Tenant\Laravel\Internal\Facilities\ScopeGenerationFacility;
use Tenant\Laravel\Internal\Facilities\SessionFacility;
use Tenant\Laravel\Internal\Facilities\SessionGeneration;

/** @internal Builds and compiles the Laravel facility composition graph and service slots. */
#[Internal]
final class FacilityComposer
{
    public static function compose(Container $app, TenantOptions $options): CompiledComposition
    {
        $config = new FrameworkConfig(static fn (): Repository => FrameworkConfig::service($app, 'config', Repository::class));
        $physical = $options->runtimeProfile === RuntimeProfile::PgDatabase;
        $services = self::services($app);

        if ($physical) {
            $verifier = VerifierResolver::runtimeVerifier($app);
            $profiles = [
                RuntimeProfile::PgDatabase->value => [
                    'version' => 1,
                    'modes' => [IsolationMode::Tenant->value, IsolationMode::Central->value],
                    'requiredCapabilities' => ['tenant:database', 'tenant:binding-verification', 'tenant:scope-generation'],
                    'bindingCapability' => 'tenant:binding-verification',
                ],
            ];
            array_unshift($services, [
                'id' => 'host:verifier',
                'slot' => 'tenant:binding/default',
                'spiVersion' => 1,
                'service' => $verifier,
                'capabilities' => ['tenant:binding-verification'],
            ]);
        } else {
            $single = ProfileRef::single();
            $profiles = [
                RuntimeProfile::Scoped->value => [
                    'version' => 1,
                    'modes' => [IsolationMode::Tenant->value, IsolationMode::Central->value],
                    'requiredCapabilities' => ['tenant:scope-generation'],
                ],
                $single->id => [
                    'version' => $single->version,
                    'modes' => [IsolationMode::Single->value],
                    'requiredCapabilities' => ['tenant:scope-generation'],
                ],
            ];
        }

        $builder = new CompositionBuilder($profiles, $services);
        $facilities = [
            'database' => [
                static fn (): DatabaseFacility => new DatabaseFacility(
                    FrameworkConfig::service($app, 'db', DatabaseManager::class),
                    $config,
                    $options->centralConnection,
                    $app,
                ),
                ['tenant:database'],
            ],
            'cache' => [
                static fn (): CacheFacility => new CacheFacility(
                    FrameworkConfig::service($app, 'cache', CacheManager::class),
                    $config,
                    $options->cacheStores,
                    $app,
                ),
                ['tenant:cache'],
            ],
            'session' => [
                static fn (): SessionFacility => new SessionFacility(
                    FrameworkConfig::service($app, 'session', SessionManager::class),
                    FrameworkConfig::service($app, 'cache', CacheManager::class),
                    $app,
                    $config,
                    FrameworkConfig::service($app, SessionGeneration::class, SessionGeneration::class),
                ),
                ['tenant:session'],
            ],
            'scope' => [
                static fn (): ScopeGenerationFacility => new ScopeGenerationFacility($app),
                ['tenant:scope-generation'],
            ],
        ];

        foreach ($facilities as $name => [$create, $capabilities]) {
            if (! $options->facilities->enabled($name)) {
                continue;
            }

            $builder->register(new ParticipantDeclaration(
                'tenant:'.$name,
                1,
                ParticipantStage::Resource,
                array_map(static fn (string $id): CapabilityId => new CapabilityId($id), $capabilities),
                [],
                ['tenant:'.$name.'/default'],
                [],
                ! $physical || $name === 'database' ? [] : ['tenant:database'],
                null,
                new ClosureParticipantFactory($create),
            ));
        }

        if ($app->bound('tenant.compose')) {
            $compose = $app->make('tenant.compose');
            if (! $compose instanceof Closure) {
                throw new InvalidArgumentException('Invalid composition hook');
            }
            $compose($builder, $app);
        }

        $composition = $builder->compile();
        $app->instance('tenant.composition', $composition);

        return $composition;
    }

    /** @return list<array{id: string, slot: string, spiVersion: int, service: object, capabilities: list<string>}> */
    private static function services(Container $app): array
    {
        if (! $app->bound('tenant.services')) {
            return [];
        }
        $services = $app->make('tenant.services');
        if (! is_array($services) || ! array_is_list($services)) {
            throw new InvalidArgumentException('Invalid services');
        }

        $result = [];
        foreach ($services as $service) {
            if (
                ! is_array($service)
                || ! is_string($service['id'] ?? null)
                || ! is_string($service['slot'] ?? null)
                || ! is_int($service['spiVersion'] ?? null)
                || ! is_object($service['service'] ?? null)
                || ! is_array($service['capabilities'] ?? null)
                || ! array_is_list($service['capabilities'])
            ) {
                throw new InvalidArgumentException('Invalid service');
            }
            foreach ($service['capabilities'] as $capability) {
                if (! is_string($capability)) {
                    throw new InvalidArgumentException('Invalid capability');
                }
            }
            $result[] = [
                'id' => $service['id'],
                'slot' => $service['slot'],
                'spiVersion' => $service['spiVersion'],
                'service' => $service['service'],
                'capabilities' => $service['capabilities'],
            ];
        }

        return $result;
    }
}
