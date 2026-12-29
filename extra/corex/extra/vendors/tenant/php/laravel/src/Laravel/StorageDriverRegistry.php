<?php

declare(strict_types=1);

namespace Tenant\Laravel\Laravel;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\FilesystemManager;
use InvalidArgumentException;
use Packman\Attributes\Api;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Contracts\Facilities\ResourceScope;
use Tenant\Laravel\Contracts\Storage\ResourceStorage;
use Tenant\Laravel\Internal\Configuration\FrameworkConfig;
use Tenant\Laravel\Internal\Storage\LocalStorage;
use Tenant\Runtime\GenerationGuard;

/**
 * Registry of named guarded ResourceStorage drivers.
 */
#[Api(since: '1.0')]
final class StorageDriverRegistry
{
    /** @var array<string, Closure(Application, ResourceScope, GenerationGuard): mixed> */
    private array $drivers = [];

    public function __construct()
    {
        $this->register(
            'local',
            static fn (Application $app, ResourceScope $scope, GenerationGuard $guard): LocalStorage => new LocalStorage(
                FrameworkConfig::service($app, 'filesystem', FilesystemManager::class),
                $guard,
                $scope,
            ),
        );
    }

    /** @param Closure(Application, ResourceScope, GenerationGuard): ResourceStorage $factory */
    public function register(string $driver, Closure $factory): self
    {
        if ($driver === '' || trim($driver) !== $driver) {
            throw new InvalidArgumentException('Storage driver name must be a non-empty trimmed string.');
        }

        $this->drivers[$driver] = $factory;

        return $this;
    }

    public function has(string $driver): bool
    {
        return isset($this->drivers[$driver]);
    }

    /** @return list<string> */
    public function drivers(): array
    {
        return array_keys($this->drivers);
    }

    public function resolve(string $driver, Application $app, ResourceScope $scope, GenerationGuard $guard): ResourceStorage
    {
        $factory = $this->drivers[$driver] ?? null;
        if ($factory === null) {
            throw new TenantFailure('facility_configuration');
        }

        $storage = $factory($app, $scope, $guard);
        if (! $storage instanceof ResourceStorage) {
            throw new TenantFailure('replacement_incompatible');
        }

        return $storage;
    }
}
