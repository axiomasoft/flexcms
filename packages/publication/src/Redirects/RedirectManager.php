<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Redirects;

use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\ScopeContext;
use FlexCMS\Publication\Routes\CompileRoutes;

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
            if ($target === $normalized) {
                throw new PublicationException('redirect_cycle', 409, 'Redirect cannot point to itself.');
            }
            if (! str_starts_with($target, '/') && ! in_array(strtolower((string) parse_url($target, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                throw new PublicationException('invalid_redirect_target', 422, 'Redirect target must be relative or http/https URL.');
            }
            // Reject redirect chains (no hop A -> B -> C).
            if (str_starts_with($target, '/')) {
                $normTarget = CompileRoutes::normalizeRequestPath($target)['normalized'];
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
}
