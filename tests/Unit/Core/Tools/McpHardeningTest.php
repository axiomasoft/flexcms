<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Tools;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Enums\PrincipalType;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Operations\Authorization\Contracts\ClientScopeAuthorizer;
use Flex\Operations\Authorization\Contracts\OperationAuthorizer;
use Flex\Operations\Authorization\Contracts\PrincipalResolver;
use Flex\Operations\Definition\Contracts\OperationRegistry;
use Flex\Operations\Errors\Contracts\ErrorMapping;
use Flex\Operations\Errors\Contracts\ResponseSerializer;
use Flex\Operations\Errors\Laravel\ProblemProjection;
use Flex\Operations\Invocation\Contracts\ContextResolver;
use Flex\Operations\Invocation\Laravel\OperationContextResolver;
use Flex\Tools\Contracts\ToolCatalogue;
use Flex\Tools\Contracts\ToolInvoker;
use Flex\Tools\Internal\ToolOperationResolver;
use Flex\Tools\Mcp\Laravel\McpToolEndpoint;
use Flex\Tools\Mcp\McpServer;
use Illuminate\Http\Request;
use Packman\Errors\Contracts\ProblemRegistry;
use PHPUnit\Framework\TestCase;

final class McpHardeningTest extends TestCase
{
    public function test_mcp_server_supports_ping_rejects_duplicate_keys_and_bounds_payload_size(): void
    {
        $server = new McpServer;

        $ping = $server->dispatchJson('{"jsonrpc":"2.0","id":1,"method":"ping","params":{}}');
        self::assertSame(200, $ping['httpStatus']);
        self::assertIsArray($ping['body']);
        self::assertEquals((object) [], $ping['body']['result'] ?? null);

        $dup = $server->dispatchJson('{"jsonrpc":"2.0","id":2,"method":"ping","method":"tools/list"}');
        self::assertIsArray($dup['body']);
        self::assertIsArray($dup['body']['error'] ?? null);
        self::assertSame(-32700, $dup['body']['error']['code']);

        $oversized = '{"jsonrpc":"2.0","id":3,"method":"ping","params":{"pad":"'.str_repeat('a', McpServer::MAX_REQUEST_BYTES).'"}}';
        $tooLarge = $server->dispatchJson($oversized);
        self::assertIsArray($tooLarge['body']);
        self::assertIsArray($tooLarge['body']['error'] ?? null);
        self::assertSame(-32600, $tooLarge['body']['error']['code']);
    }

    public function test_mcp_tool_endpoint_supports_ping_and_bounds_payload_size(): void
    {
        $principal = new class implements Principal
        {
            public function principalType(): PrincipalType
            {
                return PrincipalType::User;
            }

            public function principalId(): string
            {
                return '01950000-0000-7000-8000-000000000010';
            }
        };
        $principals = self::createStub(PrincipalResolver::class);
        $principals->method('resolve')->willReturn($principal);

        $ctxResolver = self::createStub(ContextResolver::class);
        $ctxResolver->method('resolve')->willReturn(self::createStub(RequestContext::class));

        $problems = self::createStub(ProblemRegistry::class);
        $endpoint = new McpToolEndpoint(
            contexts: new OperationContextResolver($principals, $ctxResolver),
            catalogue: self::createStub(ToolCatalogue::class),
            invoker: self::createStub(ToolInvoker::class),
            references: new ToolOperationResolver(self::createStub(OperationRegistry::class)),
            clients: self::createStub(ClientScopeAuthorizer::class),
            actions: self::createStub(OperationAuthorizer::class),
            errors: self::createStub(ErrorMapping::class),
            serializer: self::createStub(ResponseSerializer::class),
            problems: $problems,
            projection: new ProblemProjection($problems),
        );

        $pingReq = Request::create('/mcp/v1', 'POST', content: '{"jsonrpc":"2.0","id":1,"method":"ping"}');
        $pingReq->attributes->set('flex.client_id', 'client-1');
        $pingResp = $endpoint($pingReq);
        self::assertSame(200, $pingResp->getStatusCode());
        $pingData = $pingResp->getData(true);
        self::assertIsArray($pingData);
        self::assertSame([], $pingData['result'] ?? null);

        $bigContent = '{"jsonrpc":"2.0","id":2,"method":"ping","params":{"pad":"'.str_repeat('a', McpToolEndpoint::MAX_REQUEST_BYTES).'"}}';
        $bigReq = Request::create('/mcp/v1', 'POST', content: $bigContent);
        $bigReq->attributes->set('flex.client_id', 'client-1');
        $bigResp = $endpoint($bigReq);
        $bigData = $bigResp->getData(true);
        self::assertIsArray($bigData);
        self::assertIsArray($bigData['error'] ?? null);
        self::assertSame(-32600, $bigData['error']['code']);
    }
}
