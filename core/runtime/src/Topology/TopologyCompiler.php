<?php

declare(strict_types=1);

namespace Flex\Runtime\Topology;

use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Kernel\Support\AtomicFile;
use Flex\Kernel\Support\Slug;
use Flex\Operations\Bus\CompiledTopologyRouteResolver;
use Flex\Sdk\Attributes\AllowInTransaction;
use InvalidArgumentException;
use ReflectionClass;
use RuntimeException;

/**
 * Compiles scalar topology configuration into a closure-free PHP cache file.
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
        foreach ($profileRoutes as $name => $_) {
            if (RuntimeTopology::tryFrom($name) === null) {
                throw new InvalidArgumentException("Unknown topology profile '$name'.");
            }
        }

        // A profile overrides individual patterns. Empty overrides retain every
        // base route, including the catch-all used by the running bus.
        $profiles = [];
        $allSlugs = $appSlugs;
        foreach (RuntimeTopology::cases() as $profile) {
            $map = ($profileRoutes[$profile->value] ?? []) + $routes;
            $resolver = new CompiledTopologyRouteResolver($map);
            $profiles[$profile->value] = $resolver;
            foreach ($resolver->targetAppSlugs() as $slug) {
                $allSlugs[] = $slug;
            }
        }
        $normalizedRoutes = ($profileRoutes[$topology->value] ?? []) + $routes;
        $uniqueSlugs = array_values(array_unique($allSlugs));
        sort($uniqueSlugs, SORT_STRING);
        Slug::assertNoWirePrefixCollision($uniqueSlugs);
        foreach ($uniqueSlugs as $slug) {
            Slug::assertValid($slug, 'app slug', Slug::APP_WIRE_PATTERN);
        }

        $allowInTxOps = [];
        foreach ($operationHandlers as $operationId => $handlerClass) {
            if (! class_exists($handlerClass)) {
                throw new InvalidArgumentException("Missing handler for operation '$operationId'.");
            }
            $ref = new ReflectionClass($handlerClass);
            if ($ref->getAttributes(AllowInTransaction::class) === []) {
                continue;
            }

            foreach ($profiles as $profileName => $resolver) {
                $resolved = $resolver->resolve($operationId);
                if ($resolved !== 'local') {
                    throw new InvalidArgumentException(sprintf(
                        'Operation "%s" marked #[AllowInTransaction] must route to "local" in all profiles, found "%s" in "%s".',
                        $operationId,
                        $resolved ?? 'unrouted',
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

        AtomicFile::write(
            path: $targetPath,
            contents: $source,
            fileMode: 0644,
            dirMode: 0775,
            invalidateOpcache: true,
        );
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
}
