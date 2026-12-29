<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Redirects;

use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Sites\SiteScope;

/**
 * Typed manager for site-scoped manual redirects (`301`, `302`, `410`).
 */
final readonly class RedirectManager
{
    public function __construct(private RedirectRepository $repository) {}

    /** @return ?array{sourcePath: string, targetUrl: ?string, statusCode: int, active: bool, note: ?string} */
    public function match(SiteScope $scope, string $rawPath): ?array
    {
        $normalized = CompileRoutes::normalizeRequestPath($rawPath)['normalized'];

        return $this->repository->findActive($scope, $normalized);
    }

    /** @return list<array{sourcePath: string, targetUrl: ?string, statusCode: int, active: bool, note: ?string}> */
    public function all(SiteScope $scope): array
    {
        return $this->repository->listAll($scope);
    }

    public function save(
        SiteScope $scope,
        string $sourcePath,
        ?string $targetUrl,
        int $statusCode = 301,
        bool $active = true,
        ?string $note = null,
    ): void {
        if (! in_array($statusCode, [301, 302, 410], true)) {
            throw new PublicationException('invalid_redirect_status', 422, 'Redirect status code must be 301, 302, or 410.');
        }

        $normalized = CompileRoutes::normalizeRequestPath($sourcePath)['normalized'];
        if ($statusCode !== 410) {
            if ($targetUrl === null || trim($targetUrl) === '') {
                throw new PublicationException('invalid_redirect_target', 422, 'Redirect target URL is required for 301/302.');
            }
            $target = trim($targetUrl);
            if ($target === $normalized) {
                throw new PublicationException('redirect_cycle', 409, 'Redirect cannot point to itself.');
            }
            if (! str_starts_with($target, '/') && ! in_array(strtolower((string) parse_url($target, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                throw new PublicationException('invalid_redirect_target', 422, 'Redirect target must be relative or http/https URL.');
            }
            $targetUrl = $target;
        }

        $this->repository->upsert($scope, $normalized, $targetUrl, $statusCode, $active, $note);
    }

    public function remove(SiteScope $scope, string $sourcePath): void
    {
        $normalized = CompileRoutes::normalizeRequestPath($sourcePath)['normalized'];
        $this->repository->delete($scope, $normalized);
    }
}
