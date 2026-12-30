<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Laravel\Http\Middleware;

use Closure;
use FlexCMS\Foundation\Context\Contracts\ImpersonationService;
use FlexCMS\Tenancy\Laravel\Support\StatusGatePolicy;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * HTTP layer of the read-only invariant: an
 * unsafe method under an active impersonation is denied UNLESS the matched
 * route carries the {@see AllowImpersonatedWrites} marker (by alias or
 * FQCN). Reuses `corex-tenancy.status_gate.read_only_methods` (already the
 * project's one definition of "these HTTP methods are read-only") rather
 * than inventing a second config surface for the same fact.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class DenyImpersonatedWrites
{
    public function __construct(
        private ImpersonationService $impersonation,
        private StatusGatePolicy $statusGate,
    ) {}

    /** @return Response|mixed */
    public function handle(Request $request, Closure $next): mixed
    {
        if ($this->impersonation->state() === null) {
            return $next($request);
        }

        if ($this->statusGate->isReadOnlyMethod($request->method())) {
            return $next($request);
        }

        $middleware = $request->route()?->middleware() ?? [];

        if (in_array('tenancy.impersonation.allow', $middleware, true) || in_array(AllowImpersonatedWrites::class, $middleware, true)) {
            return $next($request);
        }

        abort(403);
    }
}
