<?php

declare(strict_types=1);

namespace Flex\Publication\Http;

use Flex\Access\Enums\PrincipalKind;
use Flex\Access\Laravel\AgentPrincipalIdentity;
use Flex\Publication\Mcp\CmsMcpServerFactory;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Invokable HTTP JSON-RPC 2.0 MCP endpoint (`POST /mcp/v1`).
 * Fail-closed: authenticates exclusively via the stateless `mcp` bearer-token guard
 * returning an AI agent principal bound to a delegating staff user. Ignores sessions and
 * untrusted agent identity headers.
 */
final readonly class McpHttpController
{
    public const array SECURITY_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    public function __construct(
        private CmsMcpServerFactory $factory,
        private AuthFactory $auth,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $identity = $this->auth->guard('mcp')->user();
        if (! $identity instanceof AgentPrincipalIdentity) {
            return new JsonResponse([
                'type' => 'urn:flexcms:problem:authentication-required',
                'title' => 'Authentication Required',
                'status' => 401,
                'code' => 'authentication_required',
            ], 401, self::SECURITY_HEADERS + ['Content-Type' => 'application/problem+json']);
        }

        $principal = $identity->principal;
        $server = $this->factory->build();
        $result = $server->dispatchJson(
            rawJson: $request->getContent(),
            principalKind: PrincipalKind::AiAgent,
            principalId: $principal->delegatingUserId ?? $principal->id,
            agentClientId: $principal->agentClientId,
            instance: '/mcp/v1',
            principal: $principal,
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
