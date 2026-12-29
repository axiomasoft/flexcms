<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Commands;

use Illuminate\Console\Command;
use Override;
use Packman\Attributes\Internal;
use Packman\Modules\Contracts\Compiler\ModuleCompilation;
use Packman\Modules\Contracts\Definition\ModuleDiscovery;
use Packman\Modules\Contracts\Registry\CompiledRegistryStore;
use Packman\Modules\Data\Compiler\CompiledModule;
use Packman\Modules\Exceptions\Compiler\CompilationException;
use Packman\Modules\Exceptions\Compiler\InvalidManifestException;
use Packman\Modules\Internal\Registry\CompiledModuleRegistry;
use Packman\Modules\Internal\Registry\PhpFileCompiledRegistryStore;
use Packman\Modules\Internal\Support\ModulesOptions;
use Packman\Modules\ModulesServiceProvider;
use RuntimeException;

/**
 * Deploy-hook compile pipeline: discovers module manifests, validates
 * them, applies the closed extender set in memory, then writes both the
 * per-module metadata and the full {@see CompiledRegistry} (all 10 slices)
 * atomically via {@see CompiledRegistryStore} for
 * {@see CompiledModuleRegistry} to read on the hot path. Wired into
 * `php artisan optimize` (deploy) by {@see ModulesServiceProvider}.
 *
 * @internal spec: B-10 §5.2, §7.4 item 7, P1.15
 */
#[Internal]
final class CompileModulesCommand extends Command
{
    #[Override]
    protected $signature = 'modules:compile';

    #[Override]
    protected $description = 'Discover module manifests, validate and compile their extenders.';

    public function __construct(private readonly ?ModulesOptions $options = null)
    {
        if ($options !== null) {
            $this->signature = $options->compileCommand;
        }

        parent::__construct();
    }

    public function handle(
        ModuleDiscovery $discovery,
        ModuleCompilation $compiler,
        ?ModulesOptions $options = null,
        ?CompiledRegistryStore $store = null,
    ): int {
        try {
            $manifests = $discovery->discover();
        } catch (InvalidManifestException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf('Discovered %d module manifest(s).', count($manifests)));

        try {
            $compiled = $compiler->compile($manifests);
        } catch (CompilationException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf('Compiled %d entity definition(s).', count($compiled->entities)));

        $relativeCachePath = CompiledModuleRegistry::CACHE_PATH;
        $options ??= $this->options;

        if ($options !== null) {
            $relativeCachePath = $options->cachePath;
        }

        $cachePath = $this->laravel->basePath($relativeCachePath);
        $targetStore = $store ?? new PhpFileCompiledRegistryStore($cachePath);

        try {
            $targetStore->write(
                modules: array_map(CompiledModule::fromManifest(...), $manifests),
                registry: $compiled,
            );
        } catch (RuntimeException|CompilationException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $destination = $targetStore instanceof PhpFileCompiledRegistryStore
            ? $targetStore->path()
            : $targetStore::class;

        $this->components->info(sprintf('Wrote compiled registry to %s.', $destination));

        return self::SUCCESS;
    }
}
