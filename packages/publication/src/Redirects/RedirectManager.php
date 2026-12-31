<?php

declare(strict_types=1);

namespace Flex\Publication\Redirects;

use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Internal\ScopeContext;
use Flex\Publication\Routes\CompileRoutes;

/**
 * Typed manager for site & locale scoped manual redirects (`301`, `302`, `307`, `308`, `410`).
 * Rejects self-loops and multi-hop redirect chains.
 */
final readonly class RedirectManager
{
    public function __construct(private RedirectRepository $repository) {}

    /** @return ?array{id: string, locale: string, sourcePath: string, targetPath: string, statusCode: int, active: bool} */
    public function match(object $scope, string $rawPath, ?string $locale = null): ?array
    {
        $normalized = CompileRoutes::normalizeRequestPath($rawPath)['normalized'];

        return $this->repository->findActive($scope, $normalized, $locale);
    }

    /** @return list<array{id: string, locale: string, sourcePath: string, targetPath: string, statusCode: int, active: bool}> */
    public function all(object $scope, ?string $locale = null): array
    {
        return $this->repository->listAll($scope, $locale);
    }

    public function save(
        object $scope,
        string $sourcePath,
        ?string $targetPath,
        int $statusCode = 301,
        bool $active = true,
        ?string $locale = null,
    ): void {
        if (! in_array($statusCode, [301, 302, 307, 308, 410], true)) {
            throw new PublicationException('invalid_redirect_status', 422, 'Redirect status code must be 301, 302, 307, 308, or 410.');
        }

        $ctx = ScopeContext::from($scope);
        $loc = $locale ?? $ctx->locale;
        $normalized = CompileRoutes::normalizeRequestPath($sourcePath)['normalized'];
        $target = '';

        if ($statusCode !== 410) {
            if ($targetPath === null || trim($targetPath) === '') {
                throw new PublicationException('invalid_redirect_target', 422, 'Redirect target path is required for non-410 status codes.');
            }
            $target = trim($targetPath);
            if (preg_match('/[\x00-\x1F\x7F]/', $target) === 1) {
                throw new PublicationException('invalid_redirect_target', 422, 'Redirect target must not contain control characters.');
            }
            if (! str_starts_with($target, '/') && ! in_array(strtolower((string) parse_url($target, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                throw new PublicationException('invalid_redirect_target', 422, 'Redirect target must be relative or http/https URL.');
            }
            // Normalize relative targets before self-loop and forward-chain checks.
            if (str_starts_with($target, '/')) {
                $normTarget = CompileRoutes::normalizeRequestPath($target)['normalized'];
                if ($normTarget === $normalized) {
                    throw new PublicationException('redirect_cycle', 409, 'Redirect cannot point to itself.');
                }
                $existingAtTarget = $this->repository->findActive($scope, $normTarget, $loc);
                if ($existingAtTarget !== null && $existingAtTarget['statusCode'] !== 410) {
                    throw new PublicationException('redirect_chain_forbidden', 409, "Redirect target '{$normTarget}' is itself a redirect.");
                }
                $target = $normTarget;
            }
        }

        $this->repository->upsert($ctx, $normalized, $target, $statusCode, $active, $loc);
    }

    public function remove(object $scope, string $sourcePath, ?string $locale = null): void
    {
        $normalized = CompileRoutes::normalizeRequestPath($sourcePath)['normalized'];
        $this->repository->delete($scope, $normalized, $locale);
    }

    /**
     * Compresses multi-hop redirect chains (`A -> B -> C` becomes `A -> C`) across the site/locale
     * and rejects any cycle (`A -> B -> A`) with `409 redirect_cycle`.
     *
     * @return array{
     *     checked: int,
     *     compressed: int,
     *     rewrites: list<array{locale: string, sourcePath: string, fromTarget: string, toTarget: string}>,
     * }
     */
    public function compressChains(object $scope, ?string $locale = null): array
    {
        $ctx = ScopeContext::from($scope);
        $all = $this->repository->listAll($ctx, $locale);

        /** @var array<string, array<string, array{id: string, locale: string, sourcePath: string, targetPath: string, statusCode: int, active: bool}>> $byLocale */
        $byLocale = [];
        foreach ($all as $row) {
            if (! $row['active']) {
                continue;
            }
            $byLocale[$row['locale']][$row['sourcePath']] = $row;
        }

        $rewrites = [];
        $checked = 0;

        foreach ($byLocale as $loc => $map) {
            foreach ($map as $sourcePath => $row) {
                $checked++;
                if ($row['statusCode'] === 410 || ! str_starts_with($row['targetPath'], '/')) {
                    continue;
                }

                $cursor = $row['targetPath'];
                $visited = [$sourcePath => true];
                $hops = 0;

                while (isset($map[$cursor])) {
                    $next = $map[$cursor];
                    if ($next['statusCode'] === 410 || ! str_starts_with($next['targetPath'], '/')) {
                        if ($next['statusCode'] !== 410 && $next['targetPath'] !== '') {
                            $cursor = $next['targetPath'];
                            $hops++;
                        }
                        break;
                    }
                    if (isset($visited[$cursor])) {
                        throw new PublicationException('redirect_cycle', 409, "Redirect cycle detected at '{$cursor}' (locale: {$loc}).");
                    }
                    $visited[$cursor] = true;
                    $cursor = $next['targetPath'];
                    $hops++;

                    if (isset($visited[$cursor])) {
                        throw new PublicationException('redirect_cycle', 409, "Redirect cycle detected at '{$cursor}' (locale: {$loc}).");
                    }
                    if ($hops > 64) {
                        throw new PublicationException('redirect_cycle', 409, "Redirect chain depth exceeded limit at '{$sourcePath}' (locale: {$loc}).");
                    }
                }

                if ($hops > 0 && $cursor !== $row['targetPath']) {
                    $this->repository->upsert($ctx, $sourcePath, $cursor, $row['statusCode'], true, $loc);
                    $rewrites[] = [
                        'locale' => $loc,
                        'sourcePath' => $sourcePath,
                        'fromTarget' => $row['targetPath'],
                        'toTarget' => $cursor,
                    ];
                }
            }
        }

        return [
            'checked' => $checked,
            'compressed' => count($rewrites),
            'rewrites' => $rewrites,
        ];
    }
}
