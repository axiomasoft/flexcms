<?php

declare(strict_types=1);

namespace Flex\Identity\Http;

use Closure;
use Flex\Identity\Models\StaffUser;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes the staff guard the default one for the request. It does not require a signed-in user:
 * handlers answer 401 themselves in their documented order of checks.
 */
final readonly class UseStaffGuard
{
    public function __construct(private AuthFactory $auth) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $this->auth->shouldUse(StaffUser::AUTH_GUARD);

        return $next($request);
    }
}
