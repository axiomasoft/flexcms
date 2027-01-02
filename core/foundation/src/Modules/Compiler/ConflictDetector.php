<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Compiler;

use Flex\Foundation\Modules\Data\ModuleDescriptor;
use Flex\Foundation\Modules\Exceptions\ModuleCompilationException;
use Uri\Rfc3986\Uri;

/**
 * Fail-fast conflict detector implementing K02 collision checks:
 * closures/objects, tablePrefix, physical tables, HTTP routes (Uri\Rfc3986\Uri),
 * block keys, Single-slot cardinality, and operationId uniqueness.
 */
final readonly class ConflictDetector
{
    /** @param list<ModuleDescriptor> $descriptors */
    public function assertClean(array $descriptors): void
    {
        /** @var array<string, string> $seenPrefixes */
        $seenPrefixes = [];
        /** @var array<string, string> $seenTables */
        $seenTables = [];
        /** @var array<string, string> $seenRoutes */
        $seenRoutes = [];
        /** @var array<string, string> $seenBlocks */
        $seenBlocks = [];
        /** @var array<string, string> $seenOperations */
        $seenOperations = [];
        /** @var array<string, array{owner: string, cardinality: string}> $slotDefinitions */
        $slotDefinitions = [];
        /** @var array<string, list<array{module: string, id: string}>> $slotContributors */
        $slotContributors = [];

        foreach ($descriptors as $descriptor) {
            CompiledRegistryStore::assertScalarSafe($descriptor->toArray(), 'modules.'.$descriptor->name);

            if ($descriptor->tablePrefix !== null && $descriptor->tablePrefix !== '') {
                $prefix = strtolower(trim($descriptor->tablePrefix));
                if (isset($seenPrefixes[$prefix])) {
                    throw new ModuleCompilationException(
                        ModuleCompilationException::TABLE_PREFIX_COLLISION,
                        "Table prefix '{$prefix}' collides between '{$seenPrefixes[$prefix]}' and '{$descriptor->name}'.",
                        ['prefix' => $prefix, 'existing' => $seenPrefixes[$prefix], 'module' => $descriptor->name],
                    );
                }
                $seenPrefixes[$prefix] = $descriptor->name;
            }

            foreach ($descriptor->tables as $table) {
                $normalizedTable = strtolower(trim($table));
                if ($normalizedTable === '') {
                    continue;
                }
                if (isset($seenTables[$normalizedTable])) {
                    throw new ModuleCompilationException(
                        ModuleCompilationException::TABLE_NAME_COLLISION,
                        "Table '{$normalizedTable}' collides between '{$seenTables[$normalizedTable]}' and '{$descriptor->name}'.",
                        ['table' => $normalizedTable, 'existing' => $seenTables[$normalizedTable], 'module' => $descriptor->name],
                    );
                }
                $seenTables[$normalizedTable] = $descriptor->name;
            }

            foreach ($descriptor->routes as $route) {
                $method = strtoupper(trim($route['method']));
                // {id} and {handle} match the same requests.
                $normalizedPath = preg_replace('/\{[^}]*\}/', '{}', self::normalizeRouteUri($route['uri']));
                $routeKey = $method.' '.$normalizedPath;
                if (isset($seenRoutes[$routeKey])) {
                    throw new ModuleCompilationException(
                        ModuleCompilationException::ROUTE_COLLISION,
                        "Route '{$routeKey}' collides between '{$seenRoutes[$routeKey]}' and '{$descriptor->name}'.",
                        ['route' => $routeKey, 'existing' => $seenRoutes[$routeKey], 'module' => $descriptor->name],
                    );
                }
                $seenRoutes[$routeKey] = $descriptor->name;
            }

            foreach ($descriptor->blocks as $blockKey) {
                $normalizedBlock = trim($blockKey);
                if ($normalizedBlock === '') {
                    continue;
                }
                if (isset($seenBlocks[$normalizedBlock])) {
                    throw new ModuleCompilationException(
                        ModuleCompilationException::BLOCK_KEY_COLLISION,
                        "Block key '{$normalizedBlock}' collides between '{$seenBlocks[$normalizedBlock]}' and '{$descriptor->name}'.",
                        ['block' => $normalizedBlock, 'existing' => $seenBlocks[$normalizedBlock], 'module' => $descriptor->name],
                    );
                }
                $seenBlocks[$normalizedBlock] = $descriptor->name;
            }

            foreach ($descriptor->operationIds as $operationId) {
                $normalizedOp = trim($operationId);
                if ($normalizedOp === '') {
                    continue;
                }
                if (isset($seenOperations[$normalizedOp])) {
                    throw new ModuleCompilationException(
                        ModuleCompilationException::OPERATION_ID_COLLISION,
                        "Operation ID '{$normalizedOp}' collides between '{$seenOperations[$normalizedOp]}' and '{$descriptor->name}'.",
                        ['operationId' => $normalizedOp, 'existing' => $seenOperations[$normalizedOp], 'module' => $descriptor->name],
                    );
                }
                $seenOperations[$normalizedOp] = $descriptor->name;
            }

            foreach ($descriptor->definedSlots as $slot => $meta) {
                $slotDefinitions[$slot] = [
                    'owner' => $descriptor->name,
                    'cardinality' => strtolower($meta['cardinality'] ?? 'many'),
                ];
            }

            foreach ($descriptor->slotContributions as $contribution) {
                $slotContributors[$contribution['slot']][] = [
                    'module' => $descriptor->name,
                    'id' => $contribution['id'],
                ];
            }
        }

        foreach ($slotContributors as $slot => $contributors) {
            if (! isset($slotDefinitions[$slot])) {
                continue;
            }
            $cardinality = $slotDefinitions[$slot]['cardinality'];
            $isSingle = in_array($cardinality, ['single', 'required-single', 'optional-single'], true);
            if ($isSingle && count($contributors) > 1) {
                $owners = array_map(
                    static fn (array $item): string => $item['module'].':'.$item['id'],
                    $contributors,
                );
                throw new ModuleCompilationException(
                    ModuleCompilationException::SINGLE_SLOT_CONFLICT,
                    "Single slot '{$slot}' has multiple providers: ".implode(', ', $owners),
                    ['slot' => $slot, 'cardinality' => $cardinality, 'providers' => $owners],
                );
            }
        }
    }

    /**
     * Normalizes a route URI path via PHP 8.5's native RFC 3986 Uri parser.
     */
    public static function normalizeRouteUri(string $uri): string
    {
        $trimmed = trim($uri);
        if ($trimmed === '') {
            return '/';
        }

        $prefixed = str_starts_with($trimmed, '/') ? $trimmed : '/'.$trimmed;
        $placeholders = [];
        $masked = preg_replace_callback('/\{[^{}\/]*\}/', static function (array $match) use (&$placeholders): string {
            $token = '__FLEX_PARAM_'.count($placeholders).'__';
            $placeholders[$token] = $match[0];

            return $token;
        }, $prefixed) ?? $prefixed;
        $parsed = new Uri('https://flexcms.local'.$masked);
        $path = strtr($parsed->getPath(), $placeholders);

        $collapsed = preg_replace('#/+#', '/', $path);
        $normalized = is_string($collapsed) ? $collapsed : $path;

        if ($normalized !== '/') {
            $normalized = rtrim($normalized, '/');
        }

        return $normalized === '' ? '/' : $normalized;
    }
}
