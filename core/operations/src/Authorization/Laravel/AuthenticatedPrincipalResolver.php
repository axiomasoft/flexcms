<?php

declare(strict_types=1);

namespace Flex\Operations\Authorization\Laravel;

use Flex\Access\Principal as AccessPrincipal;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Enums\PrincipalType;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Operations\Authorization\Contracts\PrincipalResolver;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Http\Request;
use Override;

final readonly class AuthenticatedPrincipalResolver implements PrincipalResolver
{
    public function __construct(
        private Factory $auth,
        private ContextStateHolder $contexts,
    ) {}

    #[Override]
    public function resolve(Request $request): ?Principal
    {
        $user = $request->user('staff')
            ?? $this->auth->guard('staff')->user()
            ?? $request->user()
            ?? $this->auth->guard()->user();

        if (! $user instanceof Principal) {
            return null;
        }

        $agentHeader = $request->header('X-Agent-Client-Id');
        if (is_string($agentHeader) && trim($agentHeader) !== '') {
            $agentClientId = trim($agentHeader);
            if (! $request->attributes->has('flex.client_id')) {
                $request->attributes->set('flex.client_id', $agentClientId);
            }

            if ($user->principalType() === PrincipalType::Agent) {
                return $user;
            }

            $context = $this->contexts->current();

            return AccessPrincipal::aiAgent(
                id: $user->principalId(),
                agentClientId: $agentClientId,
                delegatingUserId: $user->principalId(),
                tenantId: $context instanceof ExecutionContext ? $context->tenantId : null,
            );
        }

        if (! $request->attributes->has('flex.client_id')) {
            $request->attributes->set('flex.client_id', 'http-staff');
        }

        return $user;
    }
}
