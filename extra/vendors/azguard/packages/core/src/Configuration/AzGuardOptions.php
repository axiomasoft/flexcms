<?php

declare(strict_types=1);

namespace AzGuard\Configuration;

use AzGuard\Configuration\Internal\OptionsCompiler;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use Illuminate\Contracts\Config\Repository;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Data\SecretRef;
use Packman\Schema\Enums\SchemaScope;
use ReflectionClass;

/**
 * Validated, immutable compilation of `config/azguard.php` obeying a closed schema.
 */
#[Api(since: '1.0')]
final readonly class AzGuardOptions implements OptionsFactory
{
    /** Default of `decision_sets.max_subjects`. */
    public const int DEFAULT_MAX_SET_SUBJECTS = 500;

    /** @var list<string> */
    public const array ROOT_KEYS = [
        'panels',
        'storages',
        'ids',
        'sources',
        'defaults',
        'gate',
        'schedule',
        'catalog',
        'discovery',
        'decision_sets',
        'cache',
    ];

    /**
     * @param  list<string>  $panelProviders
     * @param  array<string, bool|int|string|null>  $defaults
     * @param  array<string, array<string, mixed>>  $sources
     * @param  array{permissions: string, policies: string, roles: string, scopes: string, abilities: string, queries: string, shared: string}  $discovery
     * @param  array<string, array{connection: ?string, table_prefix: string, host_keys: string}>  $storages
     * @param  array<string, class-string>  $storageConnectionResolvers
     * @param  array<string, class-string>  $storageTransactionInitializers
     * @param  array<string, class-string>  $models
     * @param  list<class-string>  $tenantResolvers
     * @param  list<class-string>  $scopeResolvers
     * @param  ?class-string  $cacheSaltProvider
     */
    private function __construct(
        private array $panelProviders,
        private array $defaults,
        private ?string $buildId,
        private ?string $catalogCachePath,
        private array $sources,
        private array $discovery,
        private array $storages,
        private array $storageConnectionResolvers,
        private array $storageTransactionInitializers,
        private string $hostKeys,
        private array $models,
        private array $tenantResolvers,
        private array $scopeResolvers,
        private bool $gateEnabled,
        private bool $scheduleEnabled,
        private ?string $pruneExpiredFrequency,
        private int $maxSetSubjects,
        private bool $cacheSigningAvailable,
        private SecretRef $cacheSigningKey,
        private ?string $cacheNamespace,
        private int $maxMemoEntries,
        private int $maxStateEntries,
        private ?string $cacheSaltProvider,
        private SchemaScope $schemaScope = SchemaScope::Central,
    ) {}

    /** @param array<array-key, mixed> $config */
    public static function fromArray(array $config, string $path = 'azguard'): self
    {
        return OptionsCompiler::fromArray($config, $path);
    }

    /**
     * @throws InvalidConfigurationException
     */
    #[Internal('Compiles repository config with AzGuard section ownership semantics.')]
    public static function fromRepository(Repository $config, ?ConfigSections $sections = null): self
    {
        return OptionsCompiler::fromRepository($config, $sections);
    }

    #[Internal('Builds an empty default options object when no repository is supplied.')]
    public static function defaultsOnly(): self
    {
        return OptionsCompiler::defaultsOnly();
    }

    /**
     * @param  list<string>  $panelProviders
     * @param  array<string, bool|int|string|null>  $defaults
     * @param  array<string, array<string, mixed>>  $sources
     * @param  array{permissions: string, policies: string, roles: string, scopes: string, abilities: string, queries: string, shared: string}  $discovery
     * @param  array<string, array{connection: ?string, table_prefix: string, host_keys: string}>  $storages
     * @param  array<string, class-string>  $storageConnectionResolvers
     * @param  array<string, class-string>  $storageTransactionInitializers
     * @param  array<string, class-string>  $models
     * @param  list<class-string>  $tenantResolvers
     * @param  list<class-string>  $scopeResolvers
     * @param  ?class-string  $cacheSaltProvider
     */
    #[Internal('Constructs an immutable AzGuardOptions instance from OptionsCompiler.')]
    public static function fromCompiled(
        array $panelProviders,
        array $defaults,
        ?string $buildId,
        ?string $catalogCachePath,
        array $sources,
        array $discovery,
        array $storages,
        array $storageConnectionResolvers,
        array $storageTransactionInitializers,
        string $hostKeys,
        array $models,
        array $tenantResolvers,
        array $scopeResolvers,
        bool $gateEnabled,
        bool $scheduleEnabled,
        ?string $pruneExpiredFrequency,
        int $maxSetSubjects,
        bool $cacheSigningAvailable,
        SecretRef $cacheSigningKey,
        ?string $cacheNamespace,
        int $maxMemoEntries,
        int $maxStateEntries,
        ?string $cacheSaltProvider,
        SchemaScope $schemaScope = SchemaScope::Central,
    ): self {
        return new self(
            panelProviders: $panelProviders,
            defaults: $defaults,
            buildId: $buildId,
            catalogCachePath: $catalogCachePath,
            sources: $sources,
            discovery: $discovery,
            storages: $storages,
            storageConnectionResolvers: $storageConnectionResolvers,
            storageTransactionInitializers: $storageTransactionInitializers,
            hostKeys: $hostKeys,
            models: $models,
            tenantResolvers: $tenantResolvers,
            scopeResolvers: $scopeResolvers,
            gateEnabled: $gateEnabled,
            scheduleEnabled: $scheduleEnabled,
            pruneExpiredFrequency: $pruneExpiredFrequency,
            maxSetSubjects: $maxSetSubjects,
            cacheSigningAvailable: $cacheSigningAvailable,
            cacheSigningKey: $cacheSigningKey,
            cacheNamespace: $cacheNamespace,
            maxMemoEntries: $maxMemoEntries,
            maxStateEntries: $maxStateEntries,
            cacheSaltProvider: $cacheSaltProvider,
            schemaScope: $schemaScope,
        );
    }

    public function cacheSigningAvailable(): bool
    {
        return $this->cacheSigningAvailable;
    }

    public function cacheSigningKey(): SecretRef
    {
        return $this->cacheSigningKey;
    }

    public function cacheNamespace(): ?string
    {
        return $this->cacheNamespace;
    }

    public function maxMemoEntries(): int
    {
        return $this->maxMemoEntries;
    }

    public function maxStateEntries(): int
    {
        return $this->maxStateEntries;
    }

    /** @return ?class-string */
    public function cacheSaltProvider(): ?string
    {
        return $this->cacheSaltProvider;
    }

    /** @return array<string, class-string> */
    public function defaultModels(): array
    {
        return $this->models;
    }

    /** @return list<class-string> */
    public function defaultTenantResolvers(): array
    {
        return $this->tenantResolvers;
    }

    /** @return list<class-string> */
    public function defaultScopeResolvers(): array
    {
        return $this->scopeResolvers;
    }

    public function gateEnabled(): bool
    {
        return $this->gateEnabled;
    }

    public function maxSetSubjects(): int
    {
        return $this->maxSetSubjects;
    }

    public function scheduleEnabled(): bool
    {
        return $this->scheduleEnabled;
    }

    public function pruneExpiredFrequency(): ?string
    {
        return $this->pruneExpiredFrequency;
    }

    /** @return array<string, array{connection: ?string, table_prefix: string, host_keys: string}> */
    public function storages(): array
    {
        return $this->storages;
    }

    /** @return array<string, class-string> */
    public function storageConnectionResolvers(): array
    {
        return $this->storageConnectionResolvers;
    }

    /** @return array<string, class-string> */
    public function storageTransactionInitializers(): array
    {
        return $this->storageTransactionInitializers;
    }

    public function hostKeys(): string
    {
        return $this->hostKeys;
    }

    public function schemaScope(): SchemaScope
    {
        return $this->schemaScope;
    }

    /** @return list<string> */
    public function panelProviders(): array
    {
        return $this->panelProviders;
    }

    /** @return array<string, bool|int|string|null> */
    public function defaults(): array
    {
        return $this->defaults;
    }

    /** @param list<class-string> $panelProviders */
    public function buildId(array $panelProviders): string
    {
        if ($this->buildId !== null) {
            return $this->buildId;
        }

        $files = [];

        foreach ($panelProviders as $provider) {
            $file = new ReflectionClass($provider)->getFileName();
            $files[$provider] = $file === false ? '' : (string) hash_file('sha256', $file);
        }

        ksort($files, SORT_STRING);

        return hash('sha256', json_encode($files, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function configuredBuildId(): ?string
    {
        return $this->buildId;
    }

    public function catalogCachePath(): ?string
    {
        return $this->catalogCachePath;
    }

    /** @return array<string, mixed> */
    public function source(string $name): array
    {
        return $this->sources[$name] ?? [];
    }

    /** @return array<string, array<string, mixed>> */
    public function sources(): array
    {
        return $this->sources;
    }

    /** @return array{permissions: string, policies: string, roles: string, scopes: string, abilities: string, queries: string, shared: string} */
    public function discovery(): array
    {
        return $this->discovery;
    }

    /** @return list<string> */
    public static function knownKeys(): array
    {
        return OptionsCompiler::knownKeys();
    }

    #[Internal('Validates cache LRU limits cleanly.')]
    public static function memoLimit(string $key, mixed $value): int
    {
        return OptionsCompiler::memoLimit($key, $value);
    }
}
