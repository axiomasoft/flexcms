<?php

declare(strict_types=1);

namespace Flex\Operations\Authorization\Laravel;

use Flex\Access\Principal as AccessPrincipal;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Enums\PrincipalType;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Operations\Authorization\Contracts\PrincipalResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Override;

final class AuthenticatedPrincipalResolver implements PrincipalResolver
{
    #[Override]
    public function resolve(Request $request): ?Principal
    {
        $user = $request->user('staff')
            ?? Auth::guard('staff')->user()
            ?? $request->user()
            ?? Auth::guard()->user();

        if (! $user instanceof Principal) {
            return null;
        }

        $agentHeader = $request->header('X-Agent-Client-Id');
        if (is_string($agentHeader) && trim($agentHeader) !== '') {
            $agentClientId = trim($agentHeader);
            if (! $request->attributes->has('corex.client_id')) {
                $request->attributes->set('corex.client_id', $agentClientId);
            }

            if ($user->principalType() === PrincipalType::Agent) {
                return $user;
            }

            $tenantId = app()->bound(ExecutionContext::class)
                ? app(ExecutionContext::class)->tenantId
                : null;

            return AccessPrincipal::aiAgent(
                id: $user->principalId(),
                agentClientId: $agentClientId,
                delegatingUserId: $user->principalId(),
                tenantId: $tenantId,
            );
        }

        if (! $request->attributes->has('corex.client_id')) {
            $request->attributes->set('corex.client_id', 'http-staff');
        }

        return $user;
    }
}
