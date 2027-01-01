<?php

declare(strict_types=1);

namespace Flex\Publication\Mcp;

use Flex\Content\Blueprints\BlueprintRegistry;
use Flex\Content\Blueprints\BlueprintTypeGenerator;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Operations\InspectBlockCatalogOperation;
use Flex\Publication\Operations\InspectSiteOperation;
use Flex\Tools\Contracts\McpResourceProvider;

/**
 * Exposes read-only MCP Resources (`flexcms://schema/*`, `flexcms://site/routes`)
 * so AI agents can inspect FlexCMS schemas, blocks, themes, and active routes deterministically.
 */
final readonly class CmsMcpResourceProvider implements McpResourceProvider
{
    public const string URI_BLUEPRINTS = 'flexcms://schema/blueprints';

    public const string URI_BLOCKS = 'flexcms://schema/blocks';

    public const string URI_THEMES = 'flexcms://schema/themes';

    public const string URI_ROUTES = 'flexcms://site/routes';

    public function __construct(
        private BlueprintRegistry $blueprints,
        private InspectBlockCatalogOperation $blocks,
        private ?InspectSiteOperation $site = null,
        private ?string $themesRoot = null,
        private BlueprintTypeGenerator $typeGenerator = new BlueprintTypeGenerator,
        private ?ContextStateHolder $context = null,
    ) {}

    public function listResources(): array
    {
        return [
            [
                'uri' => self::URI_BLUEPRINTS,
                'name' => 'FlexCMS Blueprints',
                'description' => 'Code-first content Blueprints with fields and Draft 2020-12 JSON Schemas.',
                'mimeType' => 'application/json',
            ],
            [
                'uri' => self::URI_BLOCKS,
                'name' => 'FlexCMS Block Catalog',
                'description' => 'Declarative content blocks with field schemas, allowed slots, and variants.',
                'mimeType' => 'application/json',
            ],
            [
                'uri' => self::URI_THEMES,
                'name' => 'FlexCMS Themes',
                'description' => 'Installed themes and token manifests discovered under themes/ and studio/.',
                'mimeType' => 'application/json',
            ],
            [
                'uri' => self::URI_ROUTES,
                'name' => 'Active Site Routes',
                'description' => 'Published canonical routes and active release metadata for the current ExecutionContext.',
                'mimeType' => 'application/json',
            ],
        ];
    }

    public function readResource(string $uri): ?array
    {
        $payload = match ($uri) {
            self::URI_BLUEPRINTS => $this->readBlueprints(),
            self::URI_BLOCKS => $this->blocks->execute(),
            self::URI_THEMES => $this->readThemes(),
            self::URI_ROUTES => $this->readRoutes(),
            default => null,
        };

        if ($payload === null) {
            return null;
        }

        return [
            'uri' => $uri,
            'mimeType' => 'application/json',
            'text' => json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ];
    }

    /** @return array<string, mixed> */
    private function readBlueprints(): array
    {
        $items = [];
        foreach ($this->blueprints->all() as $def) {
            $items[] = $def->toArray() + [
                'jsonSchema' => $this->typeGenerator->generateJsonSchema($def),
            ];
        }

        return ['count' => count($items), 'blueprints' => $items];
    }

    /** @return array<string, mixed> */
    private function readThemes(): array
    {
        $root = $this->themesRoot ?? (function_exists('base_path') ? base_path('themes') : '');
        $themes = [];
        if ($root !== '' && is_dir($root)) {
            $dirs = glob(rtrim($root, '/').'/*', GLOB_ONLYDIR);
            if ($dirs !== false) {
                sort($dirs, SORT_STRING);
                foreach ($dirs as $dir) {
                    $name = basename($dir);
                    $hasTokens = is_file($dir.'/tokens.json') || is_file($dir.'/theme.json');
                    $hasLayout = is_file($dir.'/layouts/site.blade.php');
                    $themes[] = [
                        'name' => $name,
                        'hasTokens' => $hasTokens,
                        'hasSiteLayout' => $hasLayout,
                    ];
                }
            }
        }

        return ['count' => count($themes), 'themes' => $themes];
    }

    /** @return array<string, mixed> */
    private function readRoutes(): array
    {
        $ctx = $this->context?->current();
        if ($this->site instanceof InspectSiteOperation && $ctx instanceof ExecutionContext) {
            return $this->site->execute($ctx);
        }

        return [
            'bound' => false,
            'routes' => [],
        ];
    }
}
