<?php

declare(strict_types=1);

namespace Flex\Tools\Mcp\Laravel;

use Flex\Access\Enums\PrincipalKind;
use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Operations\Authorization\Contracts\ClientScopeAuthorizer;
use Flex\Operations\Authorization\Contracts\OperationAuthorizer;
use Flex\Operations\Definition\Contracts\OperationRegistry;
use Flex\Operations\Definition\Data\Operation;
use Flex\Operations\Errors\Contracts\ErrorMapping;
use Flex\Operations\Errors\Contracts\ResponseSerializer;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Errors\Laravel\ProblemProjection;
use Flex\Operations\Invocation\Contracts\ClientRequestContext;
use Flex\Operations\Invocation\Data\AcceptedOperation;
use Flex\Operations\Invocation\Laravel\InvocationMetadataFactory;
use Flex\Operations\Invocation\Laravel\OperationContextResolver;
use Flex\Operations\Validation\Laravel\JsonCanonical;
use Flex\Operations\Validation\Laravel\JsonObjectFactory;
use Flex\Tools\Attributes\McpExposure;
use Flex\Tools\Contracts\McpPromptProvider;
use Flex\Tools\Contracts\McpResourceProvider;
use Flex\Tools\Contracts\ToolCatalogue;
use Flex\Tools\Contracts\ToolInvoker;
use Flex\Tools\Data\ToolCall;
use Flex\Tools\Data\ToolDescriptor;
use Flex\Tools\Data\ToolOutcome;
use Flex\Tools\Errors\Enums\ToolsErrorCode;
use Flex\Tools\Exceptions\AiActionForbiddenException;
use Flex\Tools\Internal\AiAgentPolicyGuard;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Errors\Contracts\ProblemRegistry;
use Packman\Errors\Exceptions\ProblemRegistryException;
use ReflectionClass;
use stdClass;
use Throwable;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
final readonly class McpToolEndpoint
{
    public const int MAX_REQUEST_BYTES = 1_048_576;

    private const string PROTOCOL = '2025-11-25';

    /**
     * @param  list<McpResourceProvider>  $resourceProviders
     * @param  list<McpPromptProvider>  $promptProviders
     */
    public function __construct(
        private OperationContextResolver $contexts,
        private ToolCatalogue $catalogue,
        private ToolInvoker $invoker,
        private OperationRegistry $operations,
        private ClientScopeAuthorizer $clients,
        private OperationAuthorizer $actions,
        private ErrorMapping $errors,
        private ResponseSerializer $serializer,
        private ProblemRegistry $problems,
        private ProblemProjection $projection,
        private AiAgentPolicyGuard $aiGuard = new AiAgentPolicyGuard,
        private Connection|ConnectionResolverInterface|null $auditConnection = null,
        private array $resourceProviders = [],
        private array $promptProviders = [],
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $metadata = InvocationMetadataFactory::fromRequest(request: $request, version: 'v2');

        try {
            $context = $this->contexts->resolve(request: $request, metadata: $metadata);

            $content = $request->getContent();
            if (strlen($content) > self::MAX_REQUEST_BYTES) {
                return $this->error(id: null, code: -32600, message: 'Request payload too large.');
            }

            try {
                JsonCanonical::assertWellFormed(json: $content);
                $envelope = json_decode($content);
            } catch (InvalidArgumentException) {
                return $this->error(id: null, code: -32700, message: 'Parse error.');
            }

            if (! $envelope instanceof stdClass) {
                return $this->error(id: null, code: -32600, message: 'Invalid request.');
            }
            $envelope = (array) $envelope;
            $id = $envelope['id'] ?? null;
            $method = $envelope['method'] ?? null;
            $params = $envelope['params'] ?? (object) [];

            if (($envelope['jsonrpc'] ?? null) !== '2.0' || ! is_string($method)
                || array_diff(array_keys($envelope), ['jsonrpc', 'id', 'method', 'params']) !== []
                || (! is_int($id) && ! is_string($id) && $id !== null) || ! $params instanceof stdClass) {
                return $this->error(id: null, code: -32600, message: 'Invalid request.');
            }

            if ($method === 'notifications/initialized' && $id === null) {
                $response = new JsonResponse(status: 202);
                $response->setContent('');

                return $response;
            }

            if ($id === null) {
                return $this->error(id: null, code: -32600, message: 'A request ID is required.');
            }

            return match ($method) {
                'initialize' => $this->result(id: $id, result: [
                    'protocolVersion' => self::PROTOCOL,
                    'capabilities' => [
                        'tools' => (object) [],
                        'resources' => (object) [],
                        'prompts' => (object) [],
                    ],
                    'serverInfo' => ['name' => 'CoreX Tools', 'version' => '2.0.0'],
                ]),
                'ping' => $this->result(id: $id, result: (object) []),
                'tools/list' => $this->result(id: $id, result: ['tools' => $this->tools($context)]),
                'tools/call' => $this->call(context: $context, id: $id, params: (array) $params),
                'resources/list' => $this->result(id: $id, result: ['resources' => $this->resources()]),
                'resources/read' => $this->readResource(id: $id, params: (array) $params),
                'prompts/list' => $this->result(id: $id, result: ['prompts' => $this->prompts()]),
                'prompts/get' => $this->getPrompt(id: $id, params: (array) $params),
                default => $this->error(id: $id, code: -32601, message: 'Method not found.'),
            };
        } catch (AiActionForbiddenException $forbidden) {
            return new JsonResponse(
                data: $forbidden->toProblemDetails(),
                status: 403,
                headers: ['Content-Type' => 'application/problem+json'],
            );
        } catch (Throwable $error) {
            return $this->serializer->error(error: $this->errors->map($error), metadata: $metadata);
        }
    }

    /** @return list<array<string,mixed>> */
    private function tools(ClientRequestContext $context): array
    {
        $tools = [];
        foreach ($this->catalogue->discover($context)->descriptors as $descriptor) {
            $operation = $this->operation($descriptor);

            if (! $this->visible(context: $context, descriptor: $descriptor, operation: $operation)) {
                continue;
            }
            $exposure = $operation instanceof Operation ? $this->exposureFor($operation) : null;
            if (! $operation instanceof Operation || ! $exposure instanceof McpExposure) {
                continue;
            }
            $tools[] = [
                'name' => $descriptor->wireName,
                'description' => $exposure->description !== '' ? $exposure->description : ($descriptor->description !== '' ? $descriptor->description : $descriptor->title),
                'annotations' => $exposure->annotations->toArray(),
                'inputSchema' => JsonCanonical::decodeObject($descriptor->inputSchema->canonicalJson),
                'outputSchema' => JsonCanonical::decodeObject($descriptor->outputSchema->canonicalJson),
                'canonicalCode' => $descriptor->code,
                'toolVersion' => $descriptor->toolVersion,
                'contractHash' => $descriptor->contractHash,
                'operationRef' => $descriptor->operationRef,
                'operationContractHash' => $operation->contractHash,
            ];
        }

        return $tools;
    }

    /** @param array<array-key,mixed> $params */
    private function call(ClientRequestContext $context, int|string $id, array $params): JsonResponse
    {
        $name = $params['name'] ?? null;
        $args = $params['arguments'] ?? (object) [];
        $key = $params['operationKey'] ?? null;

        if (! is_string($name) || ! $args instanceof stdClass || ($key !== null && ! is_string($key))
            || array_diff(array_keys($params), ['name', 'arguments', 'operationKey']) !== []) {
            return $this->error(id: $id, code: -32602, message: 'Invalid tool parameters.');
        }
        $descriptor = array_find($this->catalogue->discover($context)->descriptors,
            static fn (ToolDescriptor $tool): bool => $tool->wireName === $name);
        $operation = $descriptor === null ? null : $this->operation($descriptor);

        if ($descriptor === null || ($descriptor->operationRef !== null && ! $operation instanceof Operation)) {
            return $this->error(id: $id, code: -32602, message: 'Tool unavailable.');
        }

        $exposure = $operation instanceof Operation ? $this->exposureFor($operation) : null;
        if ($operation instanceof Operation && ! $exposure instanceof McpExposure) {
            return $this->error(id: $id, code: -32602, message: 'Tool unavailable.');
        }

        if ($operation instanceof Operation) {
            $principalKind = $context->principal()->principalType()->value === 'agent'
                ? PrincipalKind::AiAgent
                : PrincipalKind::Staff;
            $this->aiGuard->assertAllowed(
                principalKind: $principalKind,
                category: $exposure->category,
                instance: '/mcp/v1/tools/call',
                correlationId: $context->metadata()->correlationId,
            );
            $context = OperationContextResolver::forOperation(context: $context, operation: $operation);
            $this->recordDualIdentityAudit($context, $exposure->toolName, $exposure->category);
        }
        $named = [];
        foreach ((array) $args as $field => $value) {
            if (! is_string($field)) {
                return $this->error(id: $id, code: -32602, message: 'Tool arguments must be an object.');
            }
            $named[$field] = $value;
        }
        $result = $this->invoker->invoke(context: $context, call: new ToolCall(
            code: $descriptor->code, toolVersion: $descriptor->toolVersion, expectedContractHash: $descriptor->contractHash,
            arguments: JsonObjectFactory::fromArray($named), requestId: $context->metadata()->requestId, operationKey: $key,
        ));
        $isError = $result->outcome !== ToolOutcome::Committed;
        $body = $isError
            ? ($result->problem instanceof JsonDocument ? json_decode($result->problem->canonicalJson) : $this->toolProblem(code: $result->errorCode))
            : JsonCanonical::decodeObject($result->structuredData->canonicalJson ?? '{}');

        return $this->result(id: $id, result: [
            'content' => [['type' => 'text', 'text' => json_encode($body, JSON_THROW_ON_ERROR)]],
            'structuredContent' => (object) $body,
            'isError' => $isError,
            'replayed' => $result->replayed,
            'outcome' => match ($result->outcome) {
                ToolOutcome::Unknown => 'unknown',
                ToolOutcome::NotExecuted => 'not_executed',
                ToolOutcome::Committed => $result->accepted instanceof AcceptedOperation ? 'accepted' : 'completed',
            },
        ]);
    }

    /** @return array<string,mixed> */
    private function toolProblem(?string $code): array
    {
        try {
            $definition = $this->problems->fromWire(code: $code ?? ToolsErrorCode::InternalError->value);
        } catch (ProblemRegistryException) {
            $definition = $this->problems->get(code: ToolsErrorCode::InternalError);
        }

        return $this->projection->document(error: new ApiError(
            errorCode: $definition->code, status: $definition->defaultStatus, message: $definition->title,
            category: $definition->category, retryable: $definition->retryable,
        ));
    }

    private function operation(ToolDescriptor $descriptor): ?Operation
    {
        return array_find($this->operations->all('v2'), static fn (Operation $operation): bool => $operation->module === $descriptor->module
            && 'v2:'.$operation->id === $descriptor->operationRef);
    }

    private function exposureFor(Operation $operation): ?McpExposure
    {
        if (! class_exists($operation->handler)) {
            return null;
        }

        $reflection = new ReflectionClass($operation->handler);
        $attrs = $reflection->getAttributes(McpExposure::class);
        if ($attrs !== []) {
            return $attrs[0]->newInstance();
        }

        if ($reflection->hasMethod('handle')) {
            $methodAttrs = $reflection->getMethod('handle')->getAttributes(McpExposure::class);
            if ($methodAttrs !== []) {
                return $methodAttrs[0]->newInstance();
            }
        }

        return null;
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

    private function recordDualIdentityAudit(ClientRequestContext $context, string $toolName, string $category): void
    {
        $auditConnection = $this->auditConnection();
        if (! $auditConnection instanceof Connection) {
            return;
        }

        if ($context->principal()->principalType()->value !== 'agent') {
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
                $context->principal()->principalId(),
                $context->clientId(),
                $context->principal()->principalId(),
                'mcp.tool.'.$toolName,
                json_encode(['category' => $category], JSON_THROW_ON_ERROR),
            ],
        );
    }

    private function visible(ClientRequestContext $context, ToolDescriptor $descriptor, ?Operation $operation): bool
    {
        return $descriptor->operationRef === null
            || ($operation instanceof Operation && $operation->executionSupported
                && $this->clients->allows(operation: $operation, context: $context)
                && $this->actions->allows(operation: $operation, context: $context));
    }

    /** @return list<array{uri: string, name: string, description: string, mimeType: string}> */
    private function resources(): array
    {
        $items = [];
        foreach ($this->resourceProviders as $provider) {
            foreach ($provider->listResources() as $resource) {
                $items[$resource['uri']] = $resource;
            }
        }
        ksort($items, SORT_STRING);

        return array_values($items);
    }

    /** @param array<array-key, mixed> $params */
    private function readResource(int|string $id, array $params): JsonResponse
    {
        $uri = $params['uri'] ?? null;
        if (! is_string($uri) || trim($uri) === '') {
            return $this->error(id: $id, code: -32602, message: 'Resource URI is required.');
        }
        foreach ($this->resourceProviders as $provider) {
            $content = $provider->readResource($uri);
            if ($content !== null) {
                return $this->result(id: $id, result: ['contents' => [$content]]);
            }
        }

        return $this->error(id: $id, code: -32002, message: "Resource not found: '{$uri}'.");
    }

    /** @return list<array{name: string, description: string, arguments: list<array{name: string, description: string, required: bool}>}> */
    private function prompts(): array
    {
        $items = [];
        foreach ($this->promptProviders as $provider) {
            foreach ($provider->listPrompts() as $prompt) {
                $items[$prompt['name']] = $prompt;
            }
        }
        ksort($items, SORT_STRING);

        return array_values($items);
    }

    /** @param array<array-key, mixed> $params */
    private function getPrompt(int|string $id, array $params): JsonResponse
    {
        $name = $params['name'] ?? null;
        $rawArgs = $params['arguments'] ?? (object) [];
        if (! is_string($name) || trim($name) === '' || ! $rawArgs instanceof stdClass) {
            return $this->error(id: $id, code: -32602, message: 'Prompt name is required.');
        }
        /** @var array<string, string> $arguments */
        $arguments = [];
        foreach ((array) $rawArgs as $k => $v) {
            if (is_scalar($v)) {
                $arguments[(string) $k] = (string) $v;
            }
        }
        foreach ($this->promptProviders as $provider) {
            $prompt = $provider->getPrompt($name, $arguments);
            if ($prompt !== null) {
                return $this->result(id: $id, result: $prompt);
            }
        }

        return $this->error(id: $id, code: -32602, message: "Prompt not found: '{$name}'.");
    }

    /** @param array<string,mixed>|object $result */
    private function result(int|string $id, array|object $result): JsonResponse
    {
        return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    private function error(int|string|null $id, int $code, string $message): JsonResponse
    {
        return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]);
    }
}
