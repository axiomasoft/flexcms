<?php

declare(strict_types=1);

namespace Flex\Publication\Console;

use Flex\Content\Blueprints\BlueprintRegistry;
use Flex\Content\Blueprints\TypeDefinition;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use Flex\Publication\Mcp\CmsMcpServerFactory;
use Flex\Publication\Operations\InspectBlockCatalogOperation;
use Flex\Tools\Mcp\McpServer;
use Illuminate\Console\Command;
use Illuminate\Routing\Router;
use Throwable;

/**
 * Zero-DB introspection command exposing modules, blueprints, declarative blocks,
 * themes, routes, and MCP tools/resources/prompts in human or `--json` format.
 */
final class IntrospectCommand extends Command
{
    #[\Override]
    protected $signature = 'flex:introspect {--json : Emit machine-readable JSON output}';

    #[\Override]
    protected $description = 'Introspects FlexCMS modules, blueprints, block catalog, themes, routes, and MCP capabilities without database access.';

    public function handle(
        BlueprintRegistry $blueprints,
        InspectBlockCatalogOperation $blockCatalog,
        CmsMcpServerFactory $mcpFactory,
    ): int {
        $modules = $this->collectModules();
        $blueprintItems = array_map(
            static fn (TypeDefinition $def): array => [
                'typeKey' => $def->typeKey,
                'kind' => $def->contentKind->value,
                'schemaVersion' => $def->schemaVersion,
                'routePattern' => $def->routePattern,
                'fieldCount' => count($def->fields),
            ],
            $blueprints->all(),
        );

        $blocks = $this->collectBlocks($blockCatalog);
        $themes = $this->collectThemes();
        $routes = $this->collectRoutes();

        $mcpServer = $mcpFactory->build();
        $mcpTools = array_map(
            static fn (array $t): array => [
                'name' => $t['name'],
                'category' => $t['category'],
                'requiresElicitation' => $t['requiresElicitation'],
            ],
            $mcpServer->toolDescriptors(),
        );
        $mcpResources = $mcpServer->listResources();
        $mcpPrompts = $mcpServer->listPrompts();

        $payload = [
            'platform' => 'FlexCMS',
            'mcpProtocolVersion' => McpServer::PROTOCOL_VERSION,
            'counts' => [
                'modules' => count($modules),
                'blueprints' => count($blueprintItems),
                'blocks' => count($blocks),
                'themes' => count($themes),
                'routes' => count($routes),
                'mcpTools' => count($mcpTools),
                'mcpResources' => count($mcpResources),
                'mcpPrompts' => count($mcpPrompts),
            ],
            'modules' => $modules,
            'blueprints' => $blueprintItems,
            'blocks' => $blocks,
            'themes' => $themes,
            'routes' => $routes,
            'mcp' => [
                'tools' => $mcpTools,
                'resources' => $mcpResources,
                'prompts' => $mcpPrompts,
            ],
        ];

        if ($this->option('json') === true) {
            $this->output->writeln(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info('FlexCMS Platform Introspection');
        $this->line(sprintf(
            'Modules: %d | Blueprints: %d | Blocks: %d | Themes: %d | Routes: %d | MCP Tools: %d',
            $payload['counts']['modules'],
            $payload['counts']['blueprints'],
            $payload['counts']['blocks'],
            $payload['counts']['themes'],
            $payload['counts']['routes'],
            $payload['counts']['mcpTools'],
        ));

        return self::SUCCESS;
    }

    /** @return list<array{name: string, source: string, facets: list<string>}> */
    private function collectModules(): array
    {
        if (! $this->laravel->bound(ModuleDiscoverer::class)) {
            return [];
        }

        try {
            $discoverer = $this->laravel->make(ModuleDiscoverer::class);
            $items = [];
            foreach ($discoverer->discover() as $descriptor) {
                $items[] = [
                    'name' => $descriptor->name,
                    'source' => $descriptor->source->value,
                    'facets' => $descriptor->facets,
                ];
            }

            return $items;
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<array{key: string, slot: string, schemaVersion: int, source: string}> */
    private function collectBlocks(InspectBlockCatalogOperation $catalog): array
    {
        $fromRegistry = $catalog->execute();
        if ($fromRegistry['count'] > 0) {
            $out = [];
            foreach ($fromRegistry['blocks'] as $b) {
                $out[] = [
                    'key' => is_string($b['key'] ?? null) ? $b['key'] : '',
                    'slot' => is_string($b['slot'] ?? null) ? $b['slot'] : 'main',
                    'schemaVersion' => is_int($b['schemaVersion'] ?? null) ? $b['schemaVersion'] : 1,
                    'source' => 'compiled',
                ];
            }

            return $out;
        }

        $base = $this->laravel->basePath();
        $patterns = [
            $base.'/core/*/blocks/*/Definition.php',
            $base.'/packages/*/blocks/*/Definition.php',
            $base.'/products/*/blocks/*/Definition.php',
            $base.'/products/*/*/blocks/*/Definition.php',
            $base.'/studio/blocks/*/Definition.php',
        ];
        $files = [];
        foreach ($patterns as $pattern) {
            $matched = glob($pattern);
            if ($matched !== false) {
                array_push($files, ...$matched);
            }
        }
        sort($files, SORT_STRING);

        $blocks = [];
        foreach ($files as $file) {
            $src = file_get_contents($file);
            if (! is_string($src)) {
                continue;
            }
            $key = preg_match("/'key'\s*=>\s*'([^']+)'/", $src, $m) === 1 ? $m[1] : basename(dirname($file));
            $slot = preg_match("/'slot'\s*=>\s*'([^']+)'/", $src, $ms) === 1 ? $ms[1] : 'main';
            $version = preg_match("/'schemaVersion'\s*=>\s*(\d+)/", $src, $mv) === 1 ? (int) $mv[1] : 1;
            $blocks[] = [
                'key' => $key,
                'slot' => $slot,
                'schemaVersion' => $version,
                'source' => ltrim(str_replace($base, '', $file), '/'),
            ];
        }

        return $blocks;
    }

    /** @return list<array{name: string, hasThemeJson: bool, hasTokensJson: bool}> */
    private function collectThemes(): array
    {
        $themesRoot = $this->laravel->basePath('themes');
        if (! is_dir($themesRoot)) {
            return [];
        }
        $dirs = glob($themesRoot.'/*', GLOB_ONLYDIR);
        if ($dirs === false) {
            return [];
        }
        sort($dirs, SORT_STRING);
        $out = [];
        foreach ($dirs as $dir) {
            $out[] = [
                'name' => basename($dir),
                'hasThemeJson' => is_file($dir.'/theme.json'),
                'hasTokensJson' => is_file($dir.'/tokens.json'),
            ];
        }

        return $out;
    }

    /** @return list<array{methods: list<string>, uri: string, name: ?string}> */
    private function collectRoutes(): array
    {
        if (! $this->laravel->bound('router')) {
            return [];
        }
        /** @var Router $router */
        $router = $this->laravel->make('router');
        $out = [];
        foreach ($router->getRoutes()->getRoutes() as $route) {
            $methods = array_values(array_filter(
                $route->methods(),
                static fn (string $m): bool => $m !== 'HEAD',
            ));
            $name = $route->getName();
            $out[] = [
                'methods' => $methods,
                'uri' => $route->uri(),
                'name' => is_string($name) ? $name : null,
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['uri'], $b['uri']));

        return $out;
    }
}
