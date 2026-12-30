<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Http;

use Closure;
use Illuminate\Foundation\Application;
use InvalidArgumentException;

/**
 * Host-supplied description of one macro-cell. Every product value (URN prefix, test-guard
 * prefix, legacy Redis prefixes) arrives here from `apps/<cell>/bootstrap/app.php` (S17).
 */
final readonly class CellBootstrapConfig
{
    /**
     * @param  array<array-key, mixed>  $configOverrides  `config key => value`, applied after the service configuration loads.
     * @param  array<array-key, mixed>  $configurators  List of `Closure(Application): void`, executed after creation.
     */
    public function __construct(
        public string $basePath,
        public string $cellId,
        public string $errorUrnPrefix = 'urn:chassis:error:',
        public array $configOverrides = [],
        public ?string $testGuardPrefix = null,
        public string $schedulerLockStore = 'redis_locks',
        public bool $emitLegacyV1Code = true,
        public bool $registerDatabaseConnections = true,
        public array $configurators = [],
    ) {
        if (trim($this->basePath) === '') {
            throw new InvalidArgumentException('CellBootstrapConfig basePath must not be empty.');
        }
        if (preg_match('/\A[a-z][a-z0-9-]{0,62}\z/', $this->cellId) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid cell id "%s".', $this->cellId));
        }
        if (preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $this->schedulerLockStore) !== 1) {
            throw new InvalidArgumentException('Invalid scheduler lock cache store name.');
        }
        if ($this->testGuardPrefix !== null && preg_match('/\A[a-z][a-z0-9_]{0,30}\z/', $this->testGuardPrefix) !== 1) {
            throw new InvalidArgumentException('Invalid test guard prefix.');
        }
        foreach ($this->configOverrides as $key => $_) {
            if (! is_string($key) || $key === '') {
                throw new InvalidArgumentException('Config override keys must be non-empty strings.');
            }
        }
        if (! array_is_list($this->configurators)) {
            throw new InvalidArgumentException('CellBootstrapConfig configurators must be a list.');
        }
        foreach ($this->configurators as $configurator) {
            if (! $configurator instanceof Closure) {
                throw new InvalidArgumentException('CellBootstrapConfig configurators must be closures.');
            }
        }

        // Validates the URN prefix eagerly so a misconfigured cell fails at boot, not on its first error.
        new ProblemProjectorConfig($this->errorUrnPrefix);
    }
}
