<?php

declare(strict_types=1);

namespace Flex\Publication\Data;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Internal\CanonicalJson;

/**
 * Typed request input for ResolvePage::handle(SiteScope, Viewer, PageRequest): PageView.
 */
final readonly class PageRequest
{
    public function __construct(
        public string $rawUri,
        public string $requestHost = '',
        public string $representation = 'page_v1',
    ) {}

    /**
     * Builds a deterministic cache key scoped to (installation, site, epoch, release_no, path, locale).
     */
    public static function buildKey(
        ExecutionContext $scope,
        int $releaseNo,
        string $path,
        string $locale,
        string $representation = 'html',
        string $manifestHash = '',
    ): string {
        return 'pub:page:'.CanonicalJson::hash([
            $scope->tenantId,
            $scope->appId,
            $scope->installationId,
            $scope->scope->scopeType,
            $scope->scope->scopeId,
            $scope->restoreEpoch,
            $releaseNo,
            $path,
            $locale,
            $scope->channel,
            $representation,
            $manifestHash,
            3,
        ]);
    }
}
