<?php

declare(strict_types=1);

namespace Flex\Publication\Http\V1;

use Closure;
use Flex\Access\Data\AccessDecision;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Operations\Invocation\Data\OperationContext;
use Flex\Operations\Invocation\LocalOperationExecutor;
use Flex\Publication\Data\PageRequest;
use Flex\Publication\Data\PageView;
use Flex\Publication\Queries\ResolvePage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * HTTP API v1 single-page reader powered by `core/operations` (`LocalFastRead` + `default-deny`).
 * Guarantees identical projection, release number, and access decisions to PHP and Blade channels.
 */
final readonly class ReadPage
{
    public const array SECURITY_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    public function __construct(
        private ResolvePage $resolvePage,
        private PageMapper $pageMapper = new PageMapper,
        private ?LocalOperationExecutor $executor = null,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $ctx = $request->attributes->get(ExecutionContext::class);

        if (! $ctx instanceof ExecutionContext) {
            return new JsonResponse([
                'type' => 'urn:flex:problem:forbidden',
                'title' => 'Forbidden',
                'status' => 403,
                'code' => 'forbidden',
            ], 403, self::SECURITY_HEADERS + ['Content-Type' => 'application/problem+json']);
        }

        $opCtx = $request->attributes->get(OperationContext::class);
        if (! $opCtx instanceof OperationContext) {
            $opCtx = OperationContext::guest($ctx);
        }

        $rawPath = $request->query('path', '/');
        $path = is_string($rawPath) && $rawPath !== '' ? $rawPath : '/';

        return $this->handle(
            ctx: $ctx,
            opCtx: $opCtx,
            pageRequest: new PageRequest($path, $request->getHost(), 'page_v1'),
            policy: static fn (): AccessDecision => AccessDecision::Allow,
        );
    }

    /**
     * @param  ?(Closure(OperationContext, string, string): AccessDecision)  $policy
     */
    public function handle(
        ExecutionContext $ctx,
        OperationContext $opCtx,
        PageRequest $pageRequest,
        ?Closure $policy = null,
    ): JsonResponse {
        $result = $this->resolvePage->executeOperation(
            ctx: $ctx,
            opCtx: $opCtx,
            request: $pageRequest,
            executor: $this->executor,
            policy: $policy,
        );

        if (! $result->read->isAllowed()) {
            $status = $result->read->decision->httpStatus();
            $code = $result->read->decision->errorCode() ?? 'forbidden';

            return new JsonResponse([
                'type' => 'urn:flex:problem:'.str_replace('_', '-', $code),
                'title' => 'Forbidden',
                'status' => $status,
                'code' => $code,
            ], $status, self::SECURITY_HEADERS + ['Content-Type' => 'application/problem+json']);
        }

        $view = $result->view;
        if (! $view instanceof PageView) {
            return new JsonResponse([
                'type' => 'urn:flex:problem:not-found',
                'title' => 'Not Found',
                'status' => 404,
                'code' => 'not_found',
            ], 404, self::SECURITY_HEADERS + ['Content-Type' => 'application/problem+json']);
        }

        if ($view->isRedirect()) {
            return new JsonResponse(null, $view->status, $view->headers + self::SECURITY_HEADERS);
        }

        if ($view->status === 410) {
            return new JsonResponse(null, 410, self::SECURITY_HEADERS);
        }

        if ($view->status !== 200) {
            $code = $view->code !== '' ? $view->code : 'not_found';

            return new JsonResponse([
                'type' => 'urn:flex:problem:'.str_replace('_', '-', $code),
                'title' => $code,
                'status' => $view->status,
                'code' => $code,
            ], $view->status, self::SECURITY_HEADERS + ['Content-Type' => 'application/problem+json']);
        }

        return new JsonResponse(
            $this->pageMapper->map($view),
            200,
            self::SECURITY_HEADERS,
        );
    }
}
