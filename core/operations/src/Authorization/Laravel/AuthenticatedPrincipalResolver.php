<?php

declare(strict_types=1);

namespace Flex\Operations\Authorization\Laravel;

use Flex\Access\Contracts\StaffPrincipal;
use Flex\Access\Enums\PrincipalKind;
use Flex\Access\Laravel\AgentPrincipalIdentity;
use Flex\Access\Principal as AccessPrincipal;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\Principal;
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
        $staff = $request->user('staff') ?? $this->auth->guard('staff')->user();
        $user = $staff ?? $request->user() ?? $this->auth->guard()->user();
        if (! $user instanceof Principal) {
            return null;
        }

        // A bearer credential already identifies the agent and its grant owner. Headers cannot relabel it.
        $agent = $this->authenticatedAgent($user);
        if ($agent instanceof AccessPrincipal) {
            $context = $this->contexts->current();
            if ($agent->tenantId !== null && (! $context instanceof ExecutionContext || $context->tenantId !== $agent->tenantId)) {
                return null;
            }

            return $this->bindAgent($request, $agent);
        }

        $headers = $request->headers->all('X-Agent-Client-Id');
        if ($headers !== []) {
            $clientId = $headers[0] ?? null;
            if (! $staff instanceof Principal || count($headers) !== 1 || ! is_string($clientId) || preg_match('/\A[^\x00-\x20\x7f,]{1,128}\z/D', $clientId) !== 1) {
                return null;
            }

            return $this->delegate($request, $staff, $clientId);
        }

        if (! $request->attributes->has('flex.client_id')) {
            $request->attributes->set('flex.client_id', 'http-staff');
        }

        return $user;
    }

    private function authenticatedAgent(Principal $principal): ?AccessPrincipal
    {
        if ($principal instanceof AgentPrincipalIdentity) {
            return $principal->principal;
        }

        return $principal instanceof AccessPrincipal && $principal->kind === PrincipalKind::AiAgent ? $principal : null;
    }

    private function delegate(Request $request, Principal $staff, string $clientId): ?AccessPrincipal
    {
        $context = $this->contexts->current();
        if (! $context instanceof ExecutionContext) {
            return null;
        }

        // A customer, API key or fallback guard may share an identifier with a staff member.
        if ($staff instanceof StaffPrincipal && $staff->mayAct() && $staff->belongsToInstallation($context->installationId)) {
            $abilities = [];
        } elseif ($staff instanceof AccessPrincipal && $staff->kind === PrincipalKind::Staff && $staff->tenantId === $context->tenantId) {
            $abilities = $staff->abilities;
        } else {
            return null;
        }

        return $this->bindAgent($request, AccessPrincipal::aiAgent(
            id: $staff->principalId(),
            agentClientId: $clientId,
            delegatingUserId: $staff->principalId(),
            tenantId: $context->tenantId,
            abilities: $abilities,
        ));
    }

    private function bindAgent(Request $request, AccessPrincipal $agent): ?AccessPrincipal
    {
        $client = $request->attributes->get('flex.client_id');
        if ($client !== null && $client !== $agent->agentClientId) {
            return null;
        }
        $request->attributes->set('flex.client_id', $agent->agentClientId);

        return $agent;
    }
}
