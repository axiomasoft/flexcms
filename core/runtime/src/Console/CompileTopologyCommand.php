<?php

declare(strict_types=1);

namespace Flex\Runtime\Console;

use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Runtime\Data\TopologyOptions;
use Flex\Runtime\Topology\TopologyCompiler;
use Illuminate\Console\Command;

final class CompileTopologyCommand extends Command
{
    protected $signature = 'flex:topology:compile {--output= : Output path for compiled topology cache} {--json : Emit JSON output}';

    protected $description = 'Compile installation-wide topology routes into a scalar closure-free cache file.';

    public function handle(RuntimeTopology $topology, TopologyOptions $options, TopologyCompiler $compiler): int
    {
        $compiled = $compiler->compile($topology, $options->routes, $options->apps, $options->handlers, $options->profiles);

        $outputOption = $this->option('output');
        $targetPath = is_string($outputOption) && $outputOption !== ''
            ? $outputOption
            : $this->laravel->basePath('bootstrap/cache/flex-topology.php');

        $compiler->writeToFile($compiled, $targetPath);

        if ($this->option('json') === true) {
            $this->line(json_encode([
                'ok' => true,
                'path' => $targetPath,
                'topology' => $compiled->topology->value,
                'routeCount' => count($compiled->routes),
                'appSlugs' => $compiled->appSlugs,
                'closureFree' => true,
            ], JSON_THROW_ON_ERROR));
        } else {
            $this->info(sprintf('Compiled %d topology routes to %s.', count($compiled->routes), $targetPath));
        }

        return self::SUCCESS;
    }
}
