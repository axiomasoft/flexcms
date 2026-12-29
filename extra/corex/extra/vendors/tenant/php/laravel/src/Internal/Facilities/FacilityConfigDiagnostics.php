<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Facilities;

use Illuminate\Contracts\Config\Repository;
use Packman\Attributes\Internal;
use Packman\Doctor\Data\DoctorFinding;
use Tenant\Laravel\Configuration\TenantOptions;
use Tenant\Laravel\Enums\RuntimeProfile;

/** @internal Single source of truth for facility configuration diagnostics shared by validator and doctor. */
#[Internal]
final readonly class FacilityConfigDiagnostics
{
    /** @var list<string> */
    private const array FACILITIES = ['database', 'cache', 'session', 'storage'];

    /** @param list<string> $supportedStorageDrivers */
    public function __construct(
        private Repository $config,
        private TenantOptions $options,
        private bool $allowRewrittenDrivers = false,
        private bool $queueManaged = false,
        private array $supportedStorageDrivers = ['local'],
    ) {}

    /** @return list<DoctorFinding> */
    public function findings(): array
    {
        return [
            ...$this->checkProfileAndDatabase(),
            ...$this->checkSharedOwnership(),
            ...$this->checkCacheStores(),
            ...$this->checkStorage(),
            ...$this->checkSession(),
            ...$this->checkQueueControlCache(),
        ];
    }

    /** @return list<DoctorFinding> */
    private function checkProfileAndDatabase(): array
    {
        $findings = [];

        if ($this->options->runtimeProfile === RuntimeProfile::Scoped && $this->options->facilities->database) {
            $findings[] = DoctorFinding::error(
                code: 'tenant.doctor.scoped_database_enabled',
                message: 'Tenant database isolation must be disabled for the laravel-scoped runtime profile.',
                remediation: 'Set tenant.facilities.database to false in config/tenant.php.',
            );
        }

        $central = $this->options->centralConnection;
        if ($this->options->runtimeProfile === RuntimeProfile::PgDatabase
            && ($central === '' || $central === 'tenant' || ! is_array($this->config->get('database.connections.'.$central)))) {
            $findings[] = DoctorFinding::error(
                code: 'tenant.doctor.invalid_central_connection',
                message: sprintf('Configured central_connection "%s" is not defined in database.connections.', $central),
                remediation: 'Define the named central connection in config/database.php or update tenant.central_connection.',
                evidence: ['central_connection' => $central],
            );
        }

        return $findings;
    }

    /** @return list<DoctorFinding> */
    private function checkSharedOwnership(): array
    {
        $findings = [];

        foreach (self::FACILITIES as $facility) {
            if ($this->options->facilities->enabled($facility)) {
                continue;
            }
            $shared = $this->options->shared[$facility] ?? null;
            if ($shared === null || $shared['owner'] === '' || $shared['purpose'] === '') {
                $findings[] = DoctorFinding::error(
                    code: 'tenant.doctor.missing_shared_owner',
                    message: sprintf('Disabled facility "%s" must declare non-empty owner and purpose in tenant.shared.%s.', $facility, $facility),
                    remediation: sprintf('Add owner and purpose entries under tenant.shared.%s in config/tenant.php.', $facility),
                    evidence: ['facility' => $facility],
                );
            }
        }

        return $findings;
    }

    /** @return list<DoctorFinding> */
    private function checkCacheStores(): array
    {
        if (! $this->options->facilities->cache) {
            return [];
        }

        if ($this->options->cacheStores === []) {
            return [
                DoctorFinding::error(
                    code: 'tenant.doctor.empty_cache_stores',
                    message: 'At least one cache store must be declared in tenant.cache_stores when tenant cache isolation is enabled.',
                    remediation: 'Declare at least one redis or array store in config/tenant.php cache_stores.',
                ),
            ];
        }

        $findings = [];

        foreach ($this->options->cacheStores as $storeName) {
            if (in_array($storeName, $this->options->centralCacheStores, true)) {
                $findings[] = DoctorFinding::error(
                    code: 'tenant.doctor.cache_store_collision',
                    message: sprintf('Cache store "%s" cannot appear in both tenant.cache_stores and tenant.central_cache_stores.', $storeName),
                    remediation: 'Separate tenant-scoped and central cache stores in config/tenant.php.',
                    evidence: ['store' => $storeName],
                );

                continue;
            }

            $store = $this->config->get('cache.stores.'.$storeName);

            if (! is_array($store)) {
                $findings[] = DoctorFinding::error(
                    code: 'tenant.doctor.missing_cache_store',
                    message: sprintf('Declared tenant cache store "%s" is missing from cache.stores.', $storeName),
                    remediation: sprintf('Define cache.stores.%s in config/cache.php.', $storeName),
                    evidence: ['store' => $storeName],
                );

                continue;
            }

            $driver = $store['driver'] ?? null;
            $effectiveDriver = $this->allowRewrittenDrivers && $driver === 'tenant-guarded'
                ? ($store['tenant_driver'] ?? null)
                : $driver;

            if (! in_array($effectiveDriver, ['redis', 'array'], true)) {
                $findings[] = DoctorFinding::error(
                    code: 'tenant.doctor.unsupported_cache_driver',
                    message: sprintf('Declared tenant cache store "%s" uses unsupported driver "%s".', $storeName, is_string($effectiveDriver) ? $effectiveDriver : get_debug_type($effectiveDriver)),
                    remediation: 'Configure tenant cache stores with the "redis" or "array" driver.',
                    evidence: ['store' => $storeName],
                );

                continue;
            }

            if ($effectiveDriver === 'redis' && ! is_string($store['connection'] ?? null)) {
                $findings[] = DoctorFinding::error(
                    code: 'tenant.doctor.invalid_redis_cache_connection',
                    message: sprintf('Redis tenant cache store "%s" must declare a string Redis connection name.', $storeName),
                    remediation: sprintf('Set cache.stores.%s.connection in config/cache.php.', $storeName),
                    evidence: ['store' => $storeName],
                );
            }
        }

        $defaultStore = $this->config->get('cache.default');
        if (! in_array($defaultStore, $this->options->cacheStores, true)) {
            $findings[] = DoctorFinding::error(
                code: 'tenant.doctor.invalid_default_cache_store',
                message: sprintf('Default cache store "%s" must be included in tenant.cache_stores.', is_string($defaultStore) ? $defaultStore : get_debug_type($defaultStore)),
                remediation: 'Set cache.default to one of the stores listed in tenant.cache_stores.',
                evidence: ['default' => is_string($defaultStore) ? $defaultStore : get_debug_type($defaultStore)],
            );
        }

        return $findings;
    }

    /** @return list<DoctorFinding> */
    private function checkStorage(): array
    {
        if (! $this->options->facilities->storage || in_array($this->options->storageDriver, $this->supportedStorageDrivers, true)) {
            return [];
        }

        $allowed = implode(', ', array_map(static fn (string $driver): string => '"'.$driver.'"', $this->supportedStorageDrivers));

        return [
            DoctorFinding::error(
                code: 'tenant.doctor.unsupported_storage_driver',
                message: sprintf('Configured storage_driver "%s" is unsupported; supported drivers: %s.', $this->options->storageDriver, $allowed),
                remediation: sprintf('Register driver "%s" in StorageDriverRegistry or set tenant.storage_driver to a supported driver in config/tenant.php.', $this->options->storageDriver),
                evidence: ['storage_driver' => $this->options->storageDriver],
            ),
        ];
    }

    /** @return list<DoctorFinding> */
    private function checkSession(): array
    {
        if (! $this->options->facilities->session) {
            return [];
        }

        $driver = $this->config->get('session.driver');
        if ($driver === null) {
            return [];
        }

        if (! in_array($driver, ['file', 'redis'], true)) {
            return [
                DoctorFinding::error(
                    code: 'tenant.doctor.unsupported_session_driver',
                    message: sprintf('Session driver "%s" is unsupported when tenant session isolation is enabled.', is_string($driver) ? $driver : get_debug_type($driver)),
                    remediation: 'Set session.driver to "file" or "redis", or disable tenant.facilities.session with explicit tenant.shared.session metadata.',
                    evidence: ['driver' => is_string($driver) ? $driver : get_debug_type($driver)],
                ),
            ];
        }

        if ($driver === 'file') {
            $files = $this->config->get('session.files');
            if (! is_string($files) || ! str_starts_with($files, '/')) {
                return [
                    DoctorFinding::error(
                        code: 'tenant.doctor.invalid_session_root',
                        message: 'File-backed tenant sessions require session.files to be an absolute path.',
                        remediation: 'Set session.files to an absolute directory path in config/session.php.',
                    ),
                ];
            }

            return [];
        }

        $name = $this->config->get('session.store');
        $connection = $this->config->get('session.connection');
        if (! is_string($name)
            || in_array($name, [...$this->options->cacheStores, ...$this->options->centralCacheStores], true)
            || $name === $this->config->get('cache.default')
            || $this->config->get('cache.stores.'.$name.'.driver') !== 'redis'
            || ! is_string($connection)) {
            return [
                DoctorFinding::error(
                    code: 'tenant.doctor.invalid_redis_session_store',
                    message: 'Redis-backed tenant sessions require a dedicated Redis cache store and string session.connection.',
                    remediation: 'Configure a dedicated redis store in config/cache.php for session.store distinct from cache.default, tenant.cache_stores, and tenant.central_cache_stores, and set session.connection.',
                ),
            ];
        }

        return [];
    }

    /** @return list<DoctorFinding> */
    private function checkQueueControlCache(): array
    {
        if (! $this->queueManaged) {
            return [];
        }

        $centralStores = $this->options->centralCacheStores;
        if ($this->options->queueControlStore !== null) {
            if ($this->options->queueControlStore === '' || ! in_array($this->options->queueControlStore, $centralStores, true)) {
                return [
                    DoctorFinding::error(
                        code: 'tenant.doctor.invalid_queue_control_cache',
                        message: sprintf('Configured queue_control_store "%s" must be listed in tenant.central_cache_stores.', $this->options->queueControlStore),
                        remediation: 'Set tenant.queue_control_store to a store name listed in tenant.central_cache_stores in config/tenant.php.',
                        evidence: ['queue_control_store' => $this->options->queueControlStore],
                    ),
                ];
            }

            return [];
        }

        $controlStore = $centralStores[0] ?? null;

        if (count($centralStores) !== 1 || ! is_string($controlStore) || $controlStore === '') {
            return [
                DoctorFinding::error(
                    code: 'tenant.doctor.invalid_queue_control_cache',
                    message: 'Managed queues require exactly one cache store in tenant.central_cache_stores or an explicit tenant.queue_control_store.',
                    remediation: 'Configure tenant.central_cache_stores with a single central cache store name or set tenant.queue_control_store in config/tenant.php.',
                    evidence: ['count' => count($centralStores)],
                ),
            ];
        }

        return [];
    }
}
