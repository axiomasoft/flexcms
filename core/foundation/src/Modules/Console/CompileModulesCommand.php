<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Console;

use FlexCMS\Foundation\Modules\Compiler\CompiledRegistryStore;
use FlexCMS\Foundation\Modules\Compiler\ModuleCompiler;
use FlexCMS\Foundation\Modules\Discovery\ModuleDiscoverer;
use Illuminate\Console\Command;

/**
 * Offline module registry compiler.
 * Never opens a database connection and writes zero Closures to bootstrap/cache/flex-modules.php.
 */
final class CompileModulesCommand extends Command
{
    protected $signature = 'flex:modules:compile {--output= : Override output manifest path}';

    protected $description = 'Compile the offline module registry without a database connection (0 Closures).';

    public function handle(
        ModuleDiscoverer $discoverer,
        ModuleCompiler $compiler,
        CompiledRegistryStore $defaultStore,
    ): int {
        $outputOption = $this->option('output');
        $store = is_string($outputOption) && trim($outputOption) !== ''
            ? new CompiledRegistryStore(trim($outputOption))
            : $defaultStore;

        $descriptors = $discoverer->discover();
        $compiled = $compiler->compile($descriptors);
        $store->write($compiled);

        $this->info(sprintf(
            'Compiled %d module(s) to %s (closures=0, schemaVersion=%d).',
            count($compiled->modules),
            $store->path(),
            $compiled->schemaVersion,
        ));

        return self::SUCCESS;
    }
}
