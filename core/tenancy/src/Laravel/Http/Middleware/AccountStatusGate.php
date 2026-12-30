<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Laravel\Http\Middleware;

use Closure;
use FlexCMS\Foundation\Context\Contracts\TenantContextResolver;
use FlexCMS\Foundation\Context\Data\AccountRef;
use FlexCMS\Tenancy\Account\Contracts\AccountRead;
use FlexCMS\Tenancy\Laravel\Support\StatusGatePolicy;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Account access rules read the status from the current {@see AccountRef}; the owner identity is
 * read through the central {@see AccountRead} port. Fail-closed: `match` carries no
 * default-pass branch, an unknown status (including `pending`/`provisioning`, which
 * should never reach this middleware — cache/domain already reject them)
 * falls through to 403.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class AccountStatusGate
{
    public function __construct(
        private StatusGatePolicy $statusGate,
        private TenantContextResolver $contexts,
        private AccountRead $accounts,
        private AuthFactory $auth,
        private string $centralConnection,
    ) {}

    /** @return Response|mixed */
    public function handle(Request $request, Closure $next): mixed
    {
        $account = $this->contexts->current()->account;

        return match ($account->status) {
            'trial', 'active' => $next($request),
            'suspended' => $this->ownerOnRoute(
                request: $request,
                next: $next,
                account: $account,
                route: $this->statusGate->paymentRoute,
            ),
            'grace' => $this->graceGate(request: $request, next: $next, account: $account),
            'exporting', 'deleted' => abort(410),
            default => abort(403),
        };
    }

    /** @return Response|mixed */
    private function ownerOnRoute(
        Request $request,
        Closure $next,
        AccountRef $account,
        ?string $route,
    ): mixed {
        if (! $this->isOwner($account) || ! $this->matchesConfiguredRoute(request: $request, routeConfig: $route)) {
            abort(403);
        }

        return $next($request);
    }

    /** @return Response|mixed */
    private function graceGate(Request $request, Closure $next, AccountRef $account): mixed
    {
        if (! $this->isOwner($account)) {
            abort(403);
        }

        $readOnly = $this->statusGate->isReadOnlyMethod($request->method());
        $onExportRoute = $this->matchesConfiguredRoute(request: $request, routeConfig: $this->statusGate->exportRoute);

        if (! $readOnly && ! $onExportRoute) {
            abort(403);
        }

        return $next($request);
    }

    private function isOwner(AccountRef $account): bool
    {
        $userId = $this->auth->guard()->id();

        return $userId !== null
            && $this->accounts->ownerIdentityId(accountId: $account->id, connectionName: $this->centralConnection) === $userId;
    }

    private function matchesConfiguredRoute(Request $request, mixed $routeConfig): bool
    {
        if (! is_string($routeConfig) || $routeConfig === '') {
            return false;
        }

        if ($request->route()?->getName() === $routeConfig) {
            return true;
        }

        return $request->is(ltrim($routeConfig, '/'));
    }
}
