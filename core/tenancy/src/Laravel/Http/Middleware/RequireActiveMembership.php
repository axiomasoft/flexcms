<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Laravel\Http\Middleware;

use Closure;
use FlexCMS\Tenancy\Identity\Internal\Models\User;
use FlexCMS\Tenancy\Laravel\Support\TenancyOptions;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class RequireActiveMembership
{
    public function __construct(
        private ?TenancyOptions $options = null,
    ) {}

    /** @return Response|mixed */
    public function handle(Request $request, Closure $next): mixed
    {
        $guard = ($this->options ?? resolve(TenancyOptions::class))->membershipGuard;
        $identityId = Auth::guard($guard)->id();

        $user = $identityId === null ? null : User::query()->find($identityId);

        if ($identityId !== null && ($user === null || ! $user->is_active)) {
            Auth::guard($guard)->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            abort(403);
        }

        return $next($request);
    }
}
