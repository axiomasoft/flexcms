<?php

declare(strict_types=1);

namespace Flex\Publication\Operations;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Routes\CompileRoutes;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;

#[Operation(
    id: self::OPERATION_ID,
    version: 'v2',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/cms/site')]
#[RequiresPermission('cms.document.read')]
#[ExposeMcp('Inspects the active site publication head, theme, locales, and canonical routes.')]
final readonly class InspectSiteOperation
{
    public const string OPERATION_ID = 'cms.site.inspect';

    public function __construct(
        private ReleaseRepository $releases,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(ExecutionContext $ctx): array
    {
        $head = $this->releases->head($ctx);
        $manifest = $head->releaseNo === null ? null : $this->releases->load($ctx, $head);

        $routes = [];
        if ($manifest instanceof Manifest) {
            foreach ($this->releases->listRoutesForRelease($ctx, $manifest->releaseNo) as $route) {
                $routes[] = [
                    'kind' => (string) ($route['kind'] ?? ''),
                    'locale' => (string) ($route['locale'] ?? $ctx->locale),
                    'path' => CompileRoutes::encodeCanonicalPath((string) ($route['normalized_path'] ?? '/')),
                    'target' => (string) ($route['target'] ?? ''),
                    'indexable' => (bool) ($route['indexable'] ?? false),
                ];
            }
        }

        return [
            'installationId' => $ctx->installationId,
            'siteId' => $ctx->scope->scopeId,
            'locale' => $ctx->locale,
            'releaseNo' => $manifest?->releaseNo,
            'theme' => $manifest?->theme,
            'canonicalDomain' => $manifest?->canonicalDomain,
            'supportedLocales' => $manifest->supportedLocales ?? [$ctx->locale],
            'documentsCount' => $manifest instanceof Manifest ? count($manifest->documents) : 0,
            'routesCount' => count($routes),
            'routes' => $routes,
        ];
    }
}
