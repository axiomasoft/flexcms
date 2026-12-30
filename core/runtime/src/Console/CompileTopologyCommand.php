<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Console;

use FlexCMS\Runtime\Enums\RuntimeTopology;
use FlexCMS\Runtime\Topology\TopologyCompiler;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

final class CompileTopologyCommand extends Command
{
    protected $signature = 'flex:topology:compile {--output= : Output path for compiled topology cache} {--json : Emit JSON output}';

    protected $description = 'Compile installation-wide topology routes into a scalar closure-free cache file.';

    public function handle(ConfigRepository $config, TopologyCompiler $compiler): int
    {
        $rawTopology = $config->get('topology.mode', RuntimeTopology::Classic->value);
        $topology = RuntimeTopology::from(is_string($rawTopology) ? $rawTopology : RuntimeTopology::Classic->value);

        /** @var array<string, string> $routes */
        $routes = [];
        $rawRoutes = $config->get('topology.routes', []);
        if (is_array($rawRoutes)) {
            foreach ($rawRoutes as $op => $target) {
                if (is_string($op) && is_string($target)) {
                    $routes[$op] = $target;
                }
            }
        }

        /** @var list<string> $appSlugs */
        $appSlugs = [];
        $rawApps = $config->get('topology.apps', []);
        if (is_array($rawApps)) {
            foreach ($rawApps as $slug) {
                if (is_string($slug) && $slug !== '') {
                    $appSlugs[] = $slug;
                }
            }
        }

        /** @var array<string, class-string> $handlers */
        $handlers = [];
        $rawHandlers = $config->get('topology.handlers', []);
        if (is_array($rawHandlers)) {
            foreach ($rawHandlers as $op => $cls) {
                if (is_string($op) && is_string($cls) && class_exists($cls)) {
                    $handlers[$op] = $cls;
                }
            }
        }

        /** @var array<string, array<string, string>> $profiles */
        $profiles = [];
        $rawProfiles = $config->get('topology.profiles', []);
        if (is_array($rawProfiles)) {
            foreach ($rawProfiles as $profileName => $map) {
                if (is_string($profileName) && is_array($map)) {
                    $profileMap = [];
                    foreach ($map as $op => $target) {
                        if (is_string($op) && is_string($target)) {
                            $profileMap[$op] = $target;
                        }
                    }
                    $profiles[$profileName] = $profileMap;
                }
            }
        }

        $compiled = $compiler->compile($topology, $routes, $appSlugs, $handlers, $profiles);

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
