<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Bootstrap;

use Closure;
use FlexCMS\Runtime\Enums\RuntimeTopology;
use FlexCMS\Runtime\Http\ProblemProjectorConfig;
use Illuminate\Foundation\Application;
use InvalidArgumentException;

/**
 * Host-supplied description for AppBootstrap across all three RuntimeTopology profiles (K07).
 */
final readonly class AppBootstrapConfig
{
    public string $schedulerLockStore;

    public bool $strictBackendAffinity;

    public bool $enableContextRequestBoundary;

    public int $pmMaxRequests;

    /**
     * @param  array<array-key, mixed>  $configOverrides
     * @param  list<Closure(Application): void>  $configurators
     * @param  list<string>  $registeredAppIds
     */
    public function __construct(
        public string $basePath,
        public string $appId,
        public RuntimeTopology $topology = RuntimeTopology::Classic,
        public string $errorUrnPrefix = 'urn:flexcms:error:',
        public array $configOverrides = [],
        public ?string $testGuardPrefix = null,
        ?string $schedulerLockStore = null,
        ?bool $strictBackendAffinity = null,
        ?bool $enableContextRequestBoundary = null,
        ?int $pmMaxRequests = null,
        public bool $emitLegacyV1Code = true,
        public bool $registerDatabaseConnections = false,
        public array $configurators = [],
        public array $registeredAppIds = [],
    ) {
        if (trim($this->basePath) === '') {
            throw new InvalidArgumentException('AppBootstrapConfig basePath must not be empty.');
        }

        if (preg_match('/\A[a-z][a-z0-9_-]{0,62}\z/', $this->appId) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid app id "%s".', $this->appId));
        }

        $this->schedulerLockStore = $schedulerLockStore ?? $this->topology->defaultSchedulerLockStore();
        if (preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $this->schedulerLockStore) !== 1) {
            throw new InvalidArgumentException('Invalid scheduler lock cache store name.');
        }

        $this->strictBackendAffinity = $strictBackendAffinity ?? $this->topology->defaultStrictBackendAffinity();
        $this->enableContextRequestBoundary = $enableContextRequestBoundary ?? $this->topology->enablesContextRequestBoundary();
        $this->pmMaxRequests = $pmMaxRequests ?? $this->topology->defaultPmMaxRequests();

        if ($this->pmMaxRequests < 1) {
            throw new InvalidArgumentException('AppBootstrapConfig pmMaxRequests must be >= 1.');
        }
        if ($this->topology === RuntimeTopology::Distributed && $this->pmMaxRequests !== 1) {
            throw new InvalidArgumentException('Distributed topology requires pm.max_requests = 1.');
        }
        if ($this->testGuardPrefix !== null && preg_match('/\A[a-z][a-z0-9_]{0,30}\z/', $this->testGuardPrefix) !== 1) {
            throw new InvalidArgumentException('Invalid test guard prefix.');
        }

        foreach ($this->configOverrides as $key => $_) {
            if (! is_string($key) || $key === '') {
                throw new InvalidArgumentException('Config override keys must be non-empty strings.');
            }
        }

        AppBootstrap::assertNoAppIdCollision(array_values(array_unique([$this->appId, ...$this->registeredAppIds])));
        new ProblemProjectorConfig($this->errorUrnPrefix);
    }
}
