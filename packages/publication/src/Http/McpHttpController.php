<?php

declare(strict_types=1);

namespace Flex\Publication\Http;

use Flex\Access\Enums\PrincipalKind;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Publication\Mcp\CmsMcpServerFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Invokable HTTP JSON-RPC 2.0 MCP endpoint (`POST /mcp/v1`).
 * Fail-closed: requires an authenticated Principal (or explicit agent header + delegating user);
 * enforces `AiAgentPolicyGuard` unconditionally for AI agent requests.
 */
final readonly class McpHttpController
{
    public const array SECURITY_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    public function __construct(
        private CmsMcpServerFactory $factory,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $user = Auth::guard()->user();
        if (! is_object($user)) {
            return new JsonResponse([
                'type' => 'urn:flexcms:problem:authentication-required',
                'title' => 'Authentication Required',
                'status' => 401,
                'code' => 'authentication_required',
            ], 401, self::SECURITY_HEADERS + ['Content-Type' => 'application/problem+json']);
        }

        $principalId = $user instanceof Principal
            ? $user->principalId()
            : (string) $user->getAuthIdentifier();

        $agentClientId = $request->header('X-Agent-Client-Id');
        $isAgent = ($user instanceof Principal && $user->principalType()->value === 'agent')
            || (is_string($agentClientId) && trim($agentClientId) !== '');

        $principalKind = $isAgent ? PrincipalKind::AiAgent : PrincipalKind::Staff;

        $server = $this->factory->build();
        $result = $server->dispatchJson(
            rawJson: $request->getContent(),
            principalKind: $principalKind,
            principalId: $principalId,
            agentClientId: is_string($agentClientId) && trim($agentClientId) !== '' ? trim($agentClientId) : null,
            instance: '/mcp/v1',
            principal: $user instanceof Principal ? $user : null,
        );

        if ($result['body'] === null) {
            $response = new JsonResponse(null, $result['httpStatus'], self::SECURITY_HEADERS + $result['headers']);
            $response->setContent('');

            return $response;
        }

        return new JsonResponse(
            $result['body'],
            $result['httpStatus'],
            self::SECURITY_HEADERS + $result['headers'],
        );
    }
}
