<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Tenancy;

use Closure;
use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCMS\Runtime\Http\ContextRequestBoundaryMiddleware;
use FlexCMS\Wire\WireError;
use FlexCMS\Wire\WireOperation;
use FlexCMS\Wire\WireOutcome;
use FlexCMS\Wire\WireProtocol;
use FlexCMS\Wire\WireRequest;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Foundation\Http\Kernel as LaravelKernel;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Data\Context\Selection;
use Tenant\Exceptions\Context\ScopeRequired;

/**
 * Pre-boundary HTTP tenant admission middleware for tenant-plane cells.
 *
 * Runs strictly between CellBootstrap (outermost hygiene) and ContextRequestBoundaryMiddleware:
 * - Verifies signed Wire requests and their account/incarnation binding before entering the tenant frame;
 * - Resolves verified tenant Selection for non-Wire authenticated requests;
 * - Always clears its selection request attribute on exit so no state leaks across consecutive requests.
 */
final readonly class CellHttpTenantAdmission
{
    public const string SELECTION_ATTRIBUTE = self::class.'@selection';

    /**
     * @param  Closure(): ?CellTenantBinding  $deployedBindingResolver
     * @param  Closure(Request): ?array{protocol: WireProtocol, operation: WireOperation}  $wireRouteResolver
     * @param  (Closure(Request, CellTenantBinding): ?Selection)|null  $principalResolver
     */
    public function __construct(
        private Closure $deployedBindingResolver,
        private Closure $wireRouteResolver,
        private ?Closure $principalResolver = null,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->remove(self::SELECTION_ATTRIBUTE);
        $path = $request->getPathInfo();
        if (in_array($path, ['/up', '/ready'], true) && in_array($request->method(), ['GET', 'HEAD'], true)) {
            return $next($request);
        }

        $wireSpec = ($this->wireRouteResolver)($request);
        if ($wireSpec !== null) {
            return $this->handleWireRequest($request, $next, $wireSpec['protocol'], $wireSpec['operation']);
        }

        $deployed = ($this->deployedBindingResolver)();
        if ($deployed !== null && $this->principalResolver !== null) {
            $selection = ($this->principalResolver)($request, $deployed);
            if ($selection instanceof Selection) {
                $request->attributes->set(self::SELECTION_ATTRIBUTE, $selection);
            }
        }

        try {
            return $next($request);
        } finally {
            $request->attributes->remove(self::SELECTION_ATTRIBUTE);
        }
    }

    /** Preserve the principal's own proof for comparison with the deployed binding by the runtime. */
    public static function principalSelection(ScopeContext $scope): ?Selection
    {
        $binding = $scope->binding;
        if ($scope->scopeMode->isSystem() || ! $scope->verifyBinding || $binding?->recoveryGeneration === null
            || $binding->protocol !== 'tenant.binding/1' || $binding->ownerId !== 'tenant-postgres') {
            return null;
        }

        return CellTenantBinding::fromArray([
            'account_id' => $scope->accountId,
            'incarnation' => $scope->incarnation,
            'resource_ref' => $binding->resourceRef,
            'recovery_generation' => $binding->recoveryGeneration,
        ])?->toSelection();
    }

    public static function resolveSelection(Request $request, Container $app, string $hostAdmissionKey): Selection
    {
        $selection = $request->attributes->get(self::SELECTION_ATTRIBUTE);
        if (! $selection instanceof Selection && $app->bound($hostAdmissionKey)) {
            $admission = $app->make($hostAdmissionKey);
            if ($admission instanceof Closure) {
                $selection = $admission($request);
            }
        }
        if (! TenantSelectionMode::isTenant($selection)) {
            throw new ScopeRequired;
        }

        return $selection;
    }

    public static function installMiddleware(HttpKernelContract $kernel): void
    {
        if ($kernel instanceof LaravelKernel) {
            $kernel->prependMiddleware(ContextRequestBoundaryMiddleware::class);
            $kernel->prependMiddleware(self::class);
        }
    }

    /** @param Closure(Request): Response $next */
    private function handleWireRequest(
        Request $request,
        Closure $next,
        WireProtocol $protocol,
        WireOperation $operation,
    ): Response {
        /** @var array<string, list<string>> $headers */
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $filtered = [];
            foreach ($values as $value) {
                if (is_string($value)) {
                    $filtered[] = $value;
                }
            }
            $headers[(string) $name] = $filtered;
        }
        $wireRequest = new WireRequest(
            $request->method(),
            $request->getPathInfo(),
            $headers,
            $request->getContent(),
        );

        try {
            $call = $protocol->verifyRequest($wireRequest, $operation);
        } catch (WireError $error) {
            $rejected = $protocol->rejectRequest($wireRequest, $error);

            return new Response($rejected->body, $rejected->status, $rejected->headers);
        }

        $deployed = ($this->deployedBindingResolver)();
        if ($deployed === null) {
            $unavailable = $protocol->response(
                $call,
                $protocol->failure(
                    new WireError('tenant_binding_unavailable', 503, 'Cell tenant binding is unavailable.', true),
                    $call->traceparent,
                    WireOutcome::NotApplied,
                ),
            );

            return new Response($unavailable->body, $unavailable->status, $unavailable->headers);
        }

        if ($call->context->accountId !== $deployed->accountId || $call->context->incarnation !== $deployed->incarnation) {
            $forbidden = $protocol->response(
                $call,
                $protocol->failure(
                    new WireError('forbidden_issuer', 403, 'Wire identity does not match the deployed cell tenant binding.'),
                    $call->traceparent,
                    WireOutcome::NotApplied,
                ),
            );

            return new Response($forbidden->body, $forbidden->status, $forbidden->headers);
        }

        $request->attributes->set(self::SELECTION_ATTRIBUTE, $deployed->toSelection());

        try {
            return $next($request);
        } finally {
            $request->attributes->remove(self::SELECTION_ATTRIBUTE);
        }
    }
}
