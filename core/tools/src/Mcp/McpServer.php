<?php

declare(strict_types=1);

namespace Flex\Tools\Mcp;

use Closure;
use Flex\Access\Enums\PrincipalKind;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Operations\Definition\Data\Operation;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Validation\Laravel\JsonCanonical;
use Flex\Tools\Attributes\McpExposure;
use Flex\Tools\Attributes\ToolAnnotations;
use Flex\Tools\Contracts\McpPromptProvider;
use Flex\Tools\Contracts\McpResourceProvider;
use Flex\Tools\Exceptions\AiActionForbiddenException;
use Flex\Tools\Internal\AiAgentPolicyGuard;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionClass;
use Throwable;

/**
 * Transport-agnostic MCP 2025-11-25 JSON-RPC 2.0 server supporting both HTTP (`/mcp/v1`)
 * and `stdio` (`flex:mcp:serve`) transports.
 *
 * Strict security guarantees:
 * 1. Opt-in only: handlers MUST declare `#[McpExposure]` with explicit `ToolAnnotations`.
 * 2. Hard server-side AI policy guard (`AiAgentPolicyGuard`) blocks forbidden categories
 *    unconditionally for `PrincipalKind::AiAgent` with RFC 9457 `403 ai_action_forbidden`.
 * 3. Optional dual-identity audit logging to `sys_audit_log` for AI agent tool calls.
 */
final class McpServer
{
    public const string PROTOCOL_VERSION = '2025-11-25';

    public const int MAX_REQUEST_BYTES = 1_048_576;

    /** @var array<string, array{exposure: McpExposure, inputSchema: array<string, mixed>, handler: Closure(array<string, mixed>, PrincipalKind, string, ?string, ?Principal): array<string, mixed>, managedByBus: bool}> */
    private array $tools = [];

    /** @var list<McpResourceProvider> */
    private array $resourceProviders = [];

    /** @var list<McpPromptProvider> */
    private array $promptProviders = [];

    public function __construct(
        private readonly string $serverName = 'FlexCMS MCP',
        private readonly string $serverVersion = '2.0.0',
        private readonly AiAgentPolicyGuard $aiGuard = new AiAgentPolicyGuard,
        private readonly Connection|ConnectionResolverInterface|null $auditConnection = null,
    ) {}

    /**
     * Registers an opt-in tool handler class decorated with `#[McpExposure]`.
     *
     * @param  class-string  $handlerClass
     * @param  array<string, mixed>  $inputSchema
     * @param  Closure(array<string, mixed>, PrincipalKind, string, ?string): array<string, mixed>  $executor
     */
    public function registerHandler(string $handlerClass, array $inputSchema, Closure $executor): self
    {
        $exposure = self::extractExposure($handlerClass);
        if (! $exposure instanceof McpExposure) {
            throw new InvalidArgumentException("Handler {$handlerClass} must declare #[McpExposure] to be registered on MCP.");
        }

        $this->tools[$exposure->toolName] = [
            'exposure' => $exposure,
            'inputSchema' => $inputSchema,
            'handler' => static function (array $args, PrincipalKind $kind, string $principalId, ?string $agentClientId, ?Principal $principal = null) use ($executor): array {
                /** @var array<string, mixed> $args */
                return $executor($args, $kind, $principalId, $agentClientId);
            },
            'managedByBus' => false,
        ];

        return $this;
    }

    /**
     * Registers a compiled OperationBus-backed v2 operation exposed to MCP.
     *
     * @param  Closure(array<string, mixed>, PrincipalKind, string, ?string, ?Principal): array<string, mixed>  $executor
     */
    public function registerOperation(Operation $operation, Closure $executor): self
    {
        if (! $operation->mcp) {
            throw new InvalidArgumentException("Operation {$operation->id} is not marked for MCP exposure.");
        }

        $exposure = new McpExposure(
            toolName: $operation->id,
            category: $operation->mcpCategory,
            annotations: new ToolAnnotations(
                readOnlyHint: $operation->readOnlyHint,
                destructiveHint: $operation->destructiveHint,
                idempotentHint: $operation->idempotentHint,
                openWorldHint: $operation->openWorldHint,
            ),
            description: $operation->description,
            requiresElicitation: $operation->requiresElicitation,
        );

        /** @var array<string, mixed> $inputSchema */
        $inputSchema = json_decode($operation->requestSchema->canonicalJson, true, 512, JSON_THROW_ON_ERROR);

        $this->tools[$operation->id] = [
            'exposure' => $exposure,
            'inputSchema' => $inputSchema,
            'handler' => $executor,
            'managedByBus' => true,
        ];

        return $this;
    }

    public function addResourceProvider(McpResourceProvider $provider): self
    {
        $this->resourceProviders[] = $provider;

        return $this;
    }

    public function addPromptProvider(McpPromptProvider $provider): self
    {
        $this->promptProviders[] = $provider;

        return $this;
    }

    /** @return list<array<string, mixed>> */
    public function toolDescriptors(): array
    {
        $items = $this->tools;
        ksort($items, SORT_STRING);
        $list = [];
        foreach ($items as $entry) {
            $exp = $entry['exposure'];
            $list[] = [
                'name' => $exp->toolName,
                'description' => $exp->description,
                'category' => $exp->category,
                'requiresElicitation' => $exp->requiresElicitation,
                'annotations' => $exp->annotations->toArray(),
                'inputSchema' => $entry['inputSchema'],
            ];
        }

        return $list;
    }

    /** @return list<array{uri: string, name: string, description: string, mimeType: string}> */
    public function listResources(): array
    {
        $resources = [];
        foreach ($this->resourceProviders as $provider) {
            foreach ($provider->listResources() as $res) {
                $resources[$res['uri']] = $res;
            }
        }
        ksort($resources, SORT_STRING);

        return array_values($resources);
    }

    /** @return list<array{name: string, description: string, arguments: list<array{name: string, description: string, required: bool}>}> */
    public function listPrompts(): array
    {
        $prompts = [];
        foreach ($this->promptProviders as $provider) {
            foreach ($provider->listPrompts() as $prompt) {
                $prompts[$prompt['name']] = $prompt;
            }
        }
        ksort($prompts, SORT_STRING);

        return array_values($prompts);
    }

    /**
     * Dispatches a single raw JSON-RPC 2.0 request string.
     *
     * @return array{httpStatus: int, headers: array<string, string>, body: ?array<string, mixed>}
     */
    public function dispatchJson(
        string $rawJson,
        PrincipalKind $principalKind = PrincipalKind::AiAgent,
        string $principalId = '00000000-0000-7000-8000-000000000000',
        ?string $agentClientId = 'flexcms-mcp-client',
        string $instance = '/mcp/v1',
        ?Principal $principal = null,
    ): array {
        if (strlen($rawJson) > self::MAX_REQUEST_BYTES) {
            return $this->jsonRpcError(null, -32600, 'Request payload too large.');
        }

        try {
            JsonCanonical::assertWellFormed(json: $rawJson);
            $decoded = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return $this->jsonRpcError(null, -32700, 'Parse error.');
        }

        if (! is_array($decoded)) {
            return $this->jsonRpcError(null, -32600, 'Invalid request.');
        }

        $id = $decoded['id'] ?? null;
        $method = $decoded['method'] ?? null;
        $params = $decoded['params'] ?? [];

        if (
            ($decoded['jsonrpc'] ?? null) !== '2.0'
            || ! is_string($method)
            || (! is_int($id) && ! is_string($id) && $id !== null)
            || ! is_array($params)
        ) {
            return $this->jsonRpcError(null, -32600, 'Invalid request.');
        }

        if ($method === 'notifications/initialized' && $id === null) {
            return ['httpStatus' => 202, 'headers' => [], 'body' => null];
        }

        if ($id === null) {
            return $this->jsonRpcError(null, -32600, 'A request ID is required.');
        }

        try {
            return match ($method) {
                'initialize' => $this->jsonRpcResult($id, [
                    'protocolVersion' => self::PROTOCOL_VERSION,
                    'capabilities' => [
                        'tools' => (object) [],
                        'resources' => (object) [],
                        'prompts' => (object) [],
                    ],
                    'serverInfo' => [
                        'name' => $this->serverName,
                        'version' => $this->serverVersion,
                    ],
                ]),
                'ping' => $this->jsonRpcResult($id, (object) []),
                'tools/list' => $this->jsonRpcResult($id, ['tools' => $this->toolDescriptors()]),
                'tools/call' => $this->handleToolCall($id, $params, $principalKind, $principalId, $agentClientId, $instance, $principal),
                'resources/list' => $this->jsonRpcResult($id, ['resources' => $this->listResources()]),
                'resources/read' => $this->handleResourceRead($id, $params),
                'prompts/list' => $this->jsonRpcResult($id, ['prompts' => $this->listPrompts()]),
                'prompts/get' => $this->handlePromptGet($id, $params),
                default => $this->jsonRpcError($id, -32601, "Method '{$method}' not found."),
            };
        } catch (AiActionForbiddenException $forbidden) {
            return [
                'httpStatus' => 403,
                'headers' => ['Content-Type' => 'application/problem+json'],
                'body' => $forbidden->toProblemDetails(),
            ];
        } catch (ApiError $apiError) {
            if ($apiError->status === 401 || $apiError->status === 403) {
                return [
                    'httpStatus' => $apiError->status,
                    'headers' => ['Content-Type' => 'application/problem+json'],
                    'body' => [
                        'type' => 'urn:flexcms:problem:'.str_replace(['.', '_'], '-', $apiError->errorCode),
                        'title' => $apiError->getMessage(),
                        'status' => $apiError->status,
                        'code' => $apiError->errorCode,
                        'instance' => rtrim($instance, '/').'/tools/call',
                    ],
                ];
            }

            return $this->jsonRpcResult($id, [
                'content' => [['type' => 'text', 'text' => json_encode(['error' => $apiError->getMessage(), 'code' => $apiError->errorCode], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]],
                'isError' => true,
            ]);
        } catch (Throwable $e) {
            return $this->jsonRpcResult($id, [
                'content' => [['type' => 'text', 'text' => json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]],
                'isError' => true,
            ]);
        }
    }

    /**
     * @param  class-string  $handlerClass
     */
    public static function extractExposure(string $handlerClass): ?McpExposure
    {
        if (! class_exists($handlerClass)) {
            return null;
        }
        $ref = new ReflectionClass($handlerClass);
        $attrs = $ref->getAttributes(McpExposure::class);
        if ($attrs !== []) {
            return $attrs[0]->newInstance();
        }
        if ($ref->hasMethod('handle')) {
            $methodAttrs = $ref->getMethod('handle')->getAttributes(McpExposure::class);
            if ($methodAttrs !== []) {
                return $methodAttrs[0]->newInstance();
            }
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $params
     * @return array{httpStatus: int, headers: array<string, string>, body: array<string, mixed>}
     */
    private function handleToolCall(
        int|string $id,
        array $params,
        PrincipalKind $principalKind,
        string $principalId,
        ?string $agentClientId,
        string $instance,
        ?Principal $principal = null,
    ): array {
        $name = $params['name'] ?? null;
        $rawArgs = $params['arguments'] ?? [];
        if (! is_string($name) || ! is_array($rawArgs)) {
            return $this->jsonRpcError($id, -32602, 'Invalid tool call parameters.');
        }
        if (! isset($this->tools[$name])) {
            return $this->jsonRpcError($id, -32602, "Unknown or unexposed MCP tool '{$name}'.");
        }

        $entry = $this->tools[$name];
        $exposure = $entry['exposure'];

        if (! $entry['managedByBus']) {
            $this->aiGuard->assertAllowed(
                principalKind: $principalKind,
                category: $exposure->category,
                instance: rtrim($instance, '/').'/tools/call',
                correlationId: (string) $id,
            );
            $this->recordAudit($principalKind, $principalId, $agentClientId, $exposure->toolName, $exposure->category);
        }

        /** @var array<string, mixed> $args */
        $args = [];
        foreach ($rawArgs as $k => $v) {
            $args[(string) $k] = $v;
        }

        try {
            $data = ($entry['handler'])($args, $principalKind, $principalId, $agentClientId, $principal);
        } catch (ApiError $apiError) {
            if ($entry['managedByBus'] && $principalKind === PrincipalKind::AiAgent && in_array($exposure->category, AiAgentPolicyGuard::FORBIDDEN_CATEGORIES, true)) {
                $this->aiGuard->assertAllowed(
                    principalKind: $principalKind,
                    category: $exposure->category,
                    instance: rtrim($instance, '/').'/tools/call',
                    correlationId: (string) $id,
                );
            }

            throw $apiError;
        }

        return $this->jsonRpcResult($id, [
            'content' => [[
                'type' => 'text',
                'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ]],
            'structuredContent' => $data === [] ? (object) [] : $data,
            'isError' => false,
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $params
     * @return array{httpStatus: int, headers: array<string, string>, body: array<string, mixed>}
     */
    private function handleResourceRead(int|string $id, array $params): array
    {
        $uri = $params['uri'] ?? null;
        if (! is_string($uri) || trim($uri) === '') {
            return $this->jsonRpcError($id, -32602, 'Resource URI is required.');
        }

        foreach ($this->resourceProviders as $provider) {
            $content = $provider->readResource($uri);
            if ($content !== null) {
                return $this->jsonRpcResult($id, ['contents' => [$content]]);
            }
        }

        return $this->jsonRpcError($id, -32002, "Resource not found: '{$uri}'.");
    }

    /**
     * @param  array<array-key, mixed>  $params
     * @return array{httpStatus: int, headers: array<string, string>, body: array<string, mixed>}
     */
    private function handlePromptGet(int|string $id, array $params): array
    {
        $name = $params['name'] ?? null;
        $rawArgs = $params['arguments'] ?? [];
        if (! is_string($name) || trim($name) === '' || ! is_array($rawArgs)) {
            return $this->jsonRpcError($id, -32602, 'Prompt name is required.');
        }

        /** @var array<string, string> $arguments */
        $arguments = [];
        foreach ($rawArgs as $k => $v) {
            if (is_scalar($v)) {
                $arguments[(string) $k] = (string) $v;
            }
        }

        foreach ($this->promptProviders as $provider) {
            $prompt = $provider->getPrompt($name, $arguments);
            if ($prompt !== null) {
                return $this->jsonRpcResult($id, $prompt);
            }
        }

        return $this->jsonRpcError($id, -32602, "Prompt not found: '{$name}'.");
    }

    private function auditConnection(): ?Connection
    {
        if ($this->auditConnection instanceof Connection) {
            return $this->auditConnection;
        }
        if ($this->auditConnection instanceof ConnectionResolverInterface) {
            $resolved = $this->auditConnection->connection();

            return $resolved instanceof Connection ? $resolved : null;
        }

        return null;
    }

    private function recordAudit(
        PrincipalKind $principalKind,
        string $principalId,
        ?string $agentClientId,
        string $toolName,
        string $category,
    ): void {
        $auditConnection = $this->auditConnection();
        if (! $auditConnection instanceof Connection || $principalKind !== PrincipalKind::AiAgent) {
            return;
        }
        if ($agentClientId === null || trim($agentClientId) === '') {
            return;
        }

        $auditConnection->insert(
            <<<'SQL'
            INSERT INTO sys_audit_log (
                id, occurred_at, actor_type, actor_kind, actor_id,
                agent_client_id, delegating_user_id, action, context, created_at
            ) VALUES (
                ?::uuid, clock_timestamp(), 'ai_agent', 'ai_agent', ?::uuid,
                ?, ?::uuid, ?, ?::jsonb, clock_timestamp()
            )
            SQL,
            [
                (string) Str::uuid7(),
                $principalId,
                $agentClientId,
                $principalId,
                'mcp.tool.'.$toolName,
                json_encode(['category' => $category], JSON_THROW_ON_ERROR),
            ],
        );
    }

    /**
     * @return array{httpStatus: int, headers: array<string, string>, body: array<string, mixed>}
     */
    private function jsonRpcResult(int|string $id, mixed $result): array
    {
        return [
            'httpStatus' => 200,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => $result,
            ],
        ];
    }

    /**
     * @return array{httpStatus: int, headers: array<string, string>, body: array<string, mixed>}
     */
    private function jsonRpcError(int|string|null $id, int $code, string $message): array
    {
        return [
            'httpStatus' => 200,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => [
                'jsonrpc' => '2.0',
                'id' => $id,
                'error' => [
                    'code' => $code,
                    'message' => $message,
                ],
            ],
        ];
    }
}
