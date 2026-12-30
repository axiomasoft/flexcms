<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Topology;

use FlexCMS\Runtime\Bootstrap\AppBootstrap;
use FlexCMS\Runtime\Enums\RuntimeTopology;
use FlexCMS\Sdk\Attributes\AllowInTransaction;
use InvalidArgumentException;
use ReflectionClass;
use RuntimeException;

/**
 * Compiles scalar topology configuration into a closure-free PHP cache file (K04).
 *
 * Enforces:
 * - Route targets are strictly `local` or `wire:<appSlug>` (never UUID).
 * - Zero `a-b` vs `a_b` app slug collisions.
 * - Any operation annotated with #[AllowInTransaction] must resolve to `local` in ALL profiles.
 */
final readonly class TopologyCompiler
{
    /**
     * @param  array<string, string>  $routes  Map of operationId or `<module>.*` => `local` | `wire:<appSlug>`
     * @param  list<string>  $appSlugs
     * @param  array<string, class-string>  $operationHandlers  Map of operationId => handler class
     * @param  array<string, array<string, string>>  $profileRoutes  Optional routes across classic/modular-box/distributed
     */
    public function compile(
        RuntimeTopology $topology,
        array $routes,
        array $appSlugs = [],
        array $operationHandlers = [],
        array $profileRoutes = [],
    ): CompiledTopology {
        $allSlugs = $appSlugs;
        $normalizedRoutes = [];

        foreach ($routes as $pattern => $target) {
            if ($pattern === '') {
                throw new InvalidArgumentException('Topology routes must map non-empty operation patterns to string targets.');
            }
            $parsed = TopologyRoute::parse($target);
            $normalizedRoutes[$pattern] = $parsed->raw;
            if ($parsed->targetAppSlug !== null) {
                $allSlugs[] = $parsed->targetAppSlug;
            }
        }

        foreach ($profileRoutes as $profileName => $profileMap) {
            foreach ($profileMap as $pattern => $target) {
                $parsed = TopologyRoute::parse($target);
                if ($parsed->targetAppSlug !== null) {
                    $allSlugs[] = $parsed->targetAppSlug;
                }
                if ($profileName === '') {
                    throw new InvalidArgumentException('Topology profile names must be non-empty.');
                }
                unset($pattern);
            }
        }

        $uniqueSlugs = array_values(array_unique($allSlugs));
        sort($uniqueSlugs, SORT_STRING);
        AppBootstrap::assertNoAppIdCollision($uniqueSlugs);

        $allProfiles = [
            $topology->value => $normalizedRoutes,
            ...$profileRoutes,
        ];

        $allowInTxOps = [];
        foreach ($operationHandlers as $operationId => $handlerClass) {
            if (! class_exists($handlerClass)) {
                continue;
            }
            $ref = new ReflectionClass($handlerClass);
            if ($ref->getAttributes(AllowInTransaction::class) === []) {
                continue;
            }

            foreach ($allProfiles as $profileName => $profileMap) {
                $resolved = self::matchRoute($operationId, $profileMap);
                if ($resolved !== null && $resolved !== 'local') {
                    throw new InvalidArgumentException(sprintf(
                        'Operation "%s" marked #[AllowInTransaction] must route to "local" in all profiles, found "%s" in "%s".',
                        $operationId,
                        $resolved,
                        $profileName,
                    ));
                }
            }

            $allowInTxOps[] = $operationId;
        }

        ksort($normalizedRoutes, SORT_STRING);
        sort($allowInTxOps, SORT_STRING);

        return new CompiledTopology(
            topology: $topology,
            routes: $normalizedRoutes,
            appSlugs: $uniqueSlugs,
            allowInTransactionOperations: $allowInTxOps,
        );
    }

    public function writeToFile(CompiledTopology $compiled, string $targetPath): void
    {
        $source = $compiled->toPhpSource();
        if (! self::isClosureFree($source)) {
            throw new RuntimeException('Compiled topology artifact must be strictly closure-free.');
        }

        $dir = dirname($targetPath);
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException(sprintf('Unable to create topology cache directory "%s".', $dir));
        }

        $tmp = $targetPath.'.tmp.'.bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $source, LOCK_EX) === false || ! rename($tmp, $targetPath)) {
            @unlink($tmp);
            throw new RuntimeException(sprintf('Unable to write compiled topology file "%s".', $targetPath));
        }
    }

    public static function isClosureFree(string $phpSource): bool
    {
        $tokens = token_get_all($phpSource);
        foreach ($tokens as $token) {
            if (is_array($token) && in_array($token[0], [T_FUNCTION, T_FN], true)) {
                return false;
            }
            if (is_array($token) && $token[0] === T_STRING && strcasecmp($token[1], 'Closure') === 0) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, string> $routes */
    private static function matchRoute(string $operationId, array $routes): ?string
    {
        if (isset($routes[$operationId])) {
            return $routes[$operationId];
        }

        $bestPrefix = '';
        $bestTarget = null;
        foreach ($routes as $pattern => $target) {
            if (str_ends_with($pattern, '.*')) {
                $prefix = substr($pattern, 0, -1);
                if (str_starts_with($operationId, $prefix) && strlen($prefix) > strlen($bestPrefix)) {
                    $bestPrefix = $prefix;
                    $bestTarget = $target;
                }
            }
        }

        return $bestTarget;
    }
}
