<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Registry;

use Closure;
use Packman\Attributes\Internal;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Modules\Contracts\Registry\CompiledRegistryStore;
use Packman\Modules\Contracts\Registry\EditionAwareModuleRegistry;
use Packman\Modules\Contracts\Registry\FlushableModuleRegistry;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Packman\Modules\Contracts\Registry\ModuleRegistryCache;
use Packman\Modules\Contracts\Registry\ModuleStateReader;
use Packman\Modules\Contracts\Registry\VersionedModuleStateReader;
use Packman\Modules\Data\Compiler\CompiledModule;
use Packman\Modules\Data\Compiler\CompiledRegistry;
use Packman\Modules\Exceptions\Registry\ModuleNotFound;
use RuntimeException;

/**
 * Store-backed {@see ModuleRegistry}. `all()`/`get()` read the compiled artifact
 * written by `modules:compile` via {@see CompiledRegistryStore}; `active()`
 * intersects it with a per-account cache backed by {@see ModuleStateReader}.
 *
 * @internal spec: B-10 §5.2/§7.1, AC-3/AC-4, D39, D30/A1/A2, P1.15, A10
 */
#[Internal]
final class CompiledModuleRegistry implements EditionAwareModuleRegistry, FlushableModuleRegistry, ModuleRegistry
{
    /** @var array<string, CompiledModule>|null */
    private ?array $modules = null;

    private ?CompiledRegistry $registry = null;

    /** @var array<string, array<string, array<string, true>>>|null */
    private ?array $listenerIndex = null;

    /** @var array{modules: list<array<string, mixed>>, registry: array<array-key, mixed>}|null */
    private ?array $compiledPayload = null;

    private bool $snapshotPinned = false;

    private readonly CompiledRegistryStore $store;

    /**
     * @param  ModuleStateReader|(Closure(): ModuleStateReader)  $stateReader
     * @param  ModuleRegistryCache|(Closure(): ModuleRegistryCache)  $cache
     * @param  (Closure(ContextScopeInterface):int)|null  $versionResolver  Monotonic per-account registry epoch.
     *
     * @internal spec: D39
     */
    public function __construct(
        private readonly string $cachePath,
        private readonly ModuleStateReader|Closure $stateReader,
        private readonly ModuleRegistryCache|Closure $cache,
        private readonly ?Closure $versionResolver = null,
        private readonly bool $failIfMissing = false,
        private readonly string $compileCommand = 'modules:compile',
        ?CompiledRegistryStore $store = null,
    ) {
        $this->store = $store ?? new PhpFileCompiledRegistryStore($this->cachePath);
    }

    /** Compiled registry location, relative to the application base path. */
    public const string CACHE_PATH = 'bootstrap/cache/modules.php';

    public function all(): array
    {
        return array_values($this->modules());
    }

    public function get(string $name): CompiledModule
    {
        return $this->modules()[$name] ?? throw new ModuleNotFound($name);
    }

    public function active(ContextScopeInterface $ctx): array
    {
        $enabled = $this->enabledFor($ctx);

        return array_values(array_filter(
            $this->modules(),
            static fn (CompiledModule $module): bool => array_key_exists($module->composerName, $enabled),
        ));
    }

    public function editionFor(string $name, ContextScopeInterface $ctx): ?string
    {
        $edition = $this->enabledFor($ctx)[$name]['edition'] ?? null;

        return is_string($edition) && $edition !== '' ? $edition : null;
    }

    public function isActive(string $name, ContextScopeInterface $ctx): bool
    {
        return array_key_exists($name, $this->enabledFor($ctx))
            && array_key_exists($name, $this->modules());
    }

    public function compiled(): CompiledRegistry
    {
        return $this->rawCompiled()->detachedCopy();
    }

    public function hasListener(string $module, string $event, string $listener): bool
    {
        return isset($this->listenerIndex()[$module][$event][$listener]);
    }

    /**
     * Drop the per-process projection of the compiled artifact so long-running workers observe
     * a redeployed artifact on the next job.
     *
     * @internal spec: D39
     */
    public function flush(): void
    {
        $this->modules = null;
        $this->registry = null;
        $this->listenerIndex = null;
        $this->snapshotPinned = false;
    }

    private function rawCompiled(): CompiledRegistry
    {
        if ($this->registry !== null) {
            return $this->registry;
        }

        $data = $this->readCache();

        if ($data === null) {
            return $this->registry = CompiledRegistry::empty();
        }

        return $this->registry = CompiledRegistry::fromArray($data['registry']);
    }

    /** @return array<string, array<string, array<string, true>>> */
    private function listenerIndex(): array
    {
        if ($this->listenerIndex !== null) {
            return $this->listenerIndex;
        }

        $index = [];

        foreach ($this->rawCompiled()->listeners as $module => $events) {
            foreach ($events as $event => $listeners) {
                foreach ($listeners as $listener) {
                    $index[$module][$event][$listener] = true;
                }
            }
        }

        return $this->listenerIndex = $index;
    }

    /** @return array<string, array{state: string, edition: string}> */
    private function enabledFor(ContextScopeInterface $ctx): array
    {
        $reader = $this->stateReader instanceof Closure ? ($this->stateReader)() : $this->stateReader;
        $version = $this->versionResolver !== null
            ? ($this->versionResolver)($ctx)
            : ($reader instanceof VersionedModuleStateReader ? $reader->versionFor($ctx) : null);

        if ($version === null) {
            return $reader->enabledFor($ctx);
        }

        $cache = $this->cache instanceof Closure ? ($this->cache)() : $this->cache;

        return $cache->rememberEnabled(
            accountId: $ctx->id(),
            version: $version,
            resolver: static fn (): array => $reader->enabledFor($ctx),
        );
    }

    /** @return array<string, CompiledModule> */
    private function modules(): array
    {
        if ($this->modules !== null) {
            return $this->modules;
        }

        $data = $this->readCache();

        $modules = [];

        foreach ($data['modules'] ?? [] as $row) {
            $module = CompiledModule::fromArray($row);
            $modules[$module->composerName] = $module;
        }

        return $this->modules = $modules;
    }

    /**
     * @return array{modules: list<array<string, mixed>>, registry: array<array-key, mixed>}|null
     */
    private function readCache(): ?array
    {
        if ($this->snapshotPinned) {
            return $this->compiledPayload;
        }

        $payload = $this->store->read();

        if ($payload === null) {
            if ($this->failIfMissing) {
                throw new RuntimeException(sprintf(
                    'Compiled module registry not found at [%s]. Run `php artisan %s` (or `php artisan optimize`) as part of the deploy.',
                    $this->cachePath,
                    $this->compileCommand,
                ));
            }

            $this->compiledPayload = null;
            $this->snapshotPinned = true;

            return null;
        }

        $this->compiledPayload = $payload;
        $this->snapshotPinned = true;

        return $payload;
    }

    /** @param  list<CompiledModule>  $modules */
    public static function writeAtomic(string $path, array $modules, ?CompiledRegistry $registry = null): void
    {
        new PhpFileCompiledRegistryStore($path)->write($modules, $registry ?? CompiledRegistry::empty());
    }
}
