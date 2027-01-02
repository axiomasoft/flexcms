<?php

declare(strict_types=1);

namespace Tests\Feature\Tools;

use Closure;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Invocation\Attributes\Input;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Foundation\Invocation\Data\InvocationMetadata;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Operations\Definition\Contracts\OperationRegistry;
use Flex\Operations\Invocation\Contracts\OperationInvoker;
use Flex\Operations\Validation\Data\JsonObject;
use Flex\Operations\Validation\Data\JsonValue;
use Flex\Operations\Validation\Data\SchemaHandle;
use Flex\Operations\Validation\Data\SchemaValidation;
use Flex\Tools\Contracts\ToolExecutionGuard;
use Flex\Tools\Contracts\ToolPolicy;
use Flex\Tools\Contracts\ToolRequestContext;
use Flex\Tools\Contracts\ToolSchemaValidator;
use Flex\Tools\Data\ToolCall;
use Flex\Tools\Data\ToolDescriptor;
use Flex\Tools\Data\ToolOutcome;
use Flex\Tools\Data\ToolResult;
use Flex\Tools\Errors\Enums\ToolsErrorCode;
use Flex\Tools\Internal\ApiToolValidator;
use Flex\Tools\Internal\GuardedToolInvoker;
use Flex\Tools\Internal\ToolDescriptorFactory;
use Flex\Tools\Internal\ToolOperationResolver;
use Illuminate\Container\Container;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Packman\Modules\Data\Compiler\CompiledRegistry;
use Packman\Modules\Data\Extenders\Api;
use Packman\Modules\Exceptions\Compiler\CompilationException;
use PHPUnit\Framework\TestCase;

final class TypedDeclaredToolTest extends TestCase
{
    public function test_api_tool_validator_accepts_typed_and_legacy_and_rejects_invalid_handlers(): void
    {
        $validSchema = [
            'type' => 'object',
            'required' => ['message'],
            'properties' => [
                'message' => ['type' => 'string'],
                'count' => ['type' => 'integer'],
                'mode' => ['type' => 'string', 'enum' => ['fast', 'slow']],
            ],
            'additionalProperties' => false,
        ];
        ApiToolValidator::validate(self::toolApi(TypedEchoTool::class, inputSchema: $validSchema));
        ApiToolValidator::validate(self::toolApi(LegacyEchoTool::class));

        foreach ([
            [UntypedArrayTool::class, null],
            [MissingHandleTool::class, null],
            [NonArrayReturnTool::class, null],
            // Missing required typed parameter 'message'.
            [TypedEchoTool::class, ['type' => 'object', 'additionalProperties' => false]],
            // Incompatible property type for 'count'.
            [TypedEchoTool::class, [
                'type' => 'object',
                'required' => ['message'],
                'properties' => ['message' => ['type' => 'string'], 'count' => ['type' => 'string']],
            ]],
        ] as [$handler, $schema]) {
            try {
                ApiToolValidator::validate(self::toolApi($handler, inputSchema: $schema));
                self::fail("Expected CompilationException for {$handler}.");
            } catch (CompilationException) {
                $this->addToAssertionCount(1);
            }
        }

        // Incompatible enum value for 'mode'.
        $badEnum = [
            'type' => 'object',
            'required' => ['message'],
            'properties' => ['message' => ['type' => 'string'], 'mode' => ['type' => 'string', 'enum' => ['fast', 'invalid']]],
        ];
        try {
            ApiToolValidator::validate(self::toolApi(TypedEchoTool::class, inputSchema: $badEnum));
            self::fail('Expected CompilationException for enum mismatch.');
        } catch (CompilationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_typed_declared_tool_receives_context_principal_dependency_and_resists_spoofing(): void
    {
        TypedEchoTool::$calls = 0;
        $svc = new ToolHelperService('real-service');
        $principal = self::createStub(Principal::class);
        $principal->method('principalId')->willReturn('actor-1');
        $container = new Container;
        $container->instance(ToolHelperService::class, $svc);

        $api = self::toolApi(TypedEchoTool::class, inputSchema: [
            'type' => 'object',
            'properties' => [
                'message' => ['type' => 'string'],
                'count' => ['type' => 'integer'],
                'mode' => ['type' => 'string'],
            ],
        ]);
        $descriptor = ToolDescriptorFactory::fromDeclaration($api);
        $invoker = $this->makeInvoker(api: $api, container: $container);

        $result = $invoker->invoke(
            context: self::requestContext($principal),
            call: new ToolCall(
                code: $descriptor->code,
                toolVersion: $descriptor->toolVersion,
                expectedContractHash: $descriptor->contractHash,
                arguments: new JsonObject(json_encode([
                    'message' => 'hi',
                    'count' => '3',
                    'mode' => 'fast',
                    // Attempt to spoof dependency / context / principal names.
                    'svc' => 'spoofed-service',
                    'context' => 'spoofed-context',
                    'actor' => 'spoofed-actor',
                ], JSON_THROW_ON_ERROR)),
                requestId: UuidV7::generate(),
                operationKey: 'idem-typed-1',
            ),
        );

        self::assertSame(ToolOutcome::Committed, $result->outcome, $result->errorCode ?? 'ok');
        self::assertSame(1, TypedEchoTool::$calls);
        $expected = [
            'actor' => 'actor-1',
            'contractHash' => $descriptor->contractHash,
            'count' => 3,
            'message' => 'hi',
            'mode' => 'fast',
            'operationKey' => 'idem-typed-1',
            'service' => 'real-service',
        ];
        self::assertNotNull($result->structuredData);
        self::assertSame($expected, json_decode($result->structuredData->canonicalJson, true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_typed_declared_tool_preserves_check_ordering_and_replay(): void
    {
        TypedEchoTool::$calls = 0;
        $principal = self::createStub(Principal::class);
        $principal->method('principalId')->willReturn('actor-1');
        $container = new Container;
        $container->instance(ToolHelperService::class, new ToolHelperService('real'));
        $api = self::toolApi(TypedEchoTool::class);
        $descriptor = ToolDescriptorFactory::fromDeclaration($api);

        $makeCall = static fn (string $hash, string $args = '{"message":"ok","count":1,"mode":"fast"}'): ToolCall => new ToolCall(
            code: $descriptor->code,
            toolVersion: $descriptor->toolVersion,
            expectedContractHash: $hash,
            arguments: new JsonObject($args),
            requestId: UuidV7::generate(),
            operationKey: 'idem-order-1',
        );

        // 1. Contract hash mismatch runs before policy, input, guard and handler.
        $order = [];
        $res1 = $this->makeInvoker($api, $container, policyAllows: true, inputValid: true, log: $order)
            ->invoke(self::requestContext($principal), $makeCall(str_repeat('0', 64)));
        self::assertSame(ToolsErrorCode::ToolRevisionConflict->value, $res1->errorCode);
        self::assertSame([], $order);

        // 2. Policy denial runs before input, guard and handler.
        $order = [];
        $res2 = $this->makeInvoker($api, $container, policyAllows: false, inputValid: false, log: $order)
            ->invoke(self::requestContext($principal), $makeCall($descriptor->contractHash));
        self::assertSame(ToolsErrorCode::ToolUnavailable->value, $res2->errorCode);
        self::assertSame(['policy'], $order);

        // 3. Invalid input runs before guard and handler.
        $order = [];
        $res3 = $this->makeInvoker($api, $container, policyAllows: true, inputValid: false, log: $order)
            ->invoke(self::requestContext($principal), $makeCall($descriptor->contractHash));
        self::assertSame(ToolsErrorCode::InputInvalid->value, $res3->errorCode);
        self::assertSame(['policy', 'validate_input'], $order);

        // 4. Guard denial (e.g. rate limit) runs before handler.
        $order = [];
        $guardDeny = new class($order) implements ToolExecutionGuard
        {
            /** @param list<string> $log */
            public function __construct(private array &$log) {}

            public function execute(ToolDescriptor $tool, RequestContext $context, ToolCall $call, Closure $effect): ToolResult
            {
                $this->log[] = 'guard_deny';

                return new ToolResult(ToolOutcome::NotExecuted, null, ToolsErrorCode::RateLimited->value, $call->operationKey, false);
            }
        };
        $res4 = $this->makeInvoker($api, $container, guard: $guardDeny, log: $order)
            ->invoke(self::requestContext($principal), $makeCall($descriptor->contractHash));
        self::assertSame(ToolsErrorCode::RateLimited->value, $res4->errorCode);
        self::assertSame(['policy', 'validate_input', 'guard_deny'], $order);

        // 5. Replay returns cached result without invoking handler.
        $cached = new ToolResult(ToolOutcome::Committed, new JsonObject('{"cached":true}'), null, 'idem-order-1', true);
        $guardReplay = new readonly class($cached) implements ToolExecutionGuard
        {
            public function __construct(private ToolResult $cached) {}

            public function execute(ToolDescriptor $tool, RequestContext $context, ToolCall $call, Closure $effect): ToolResult
            {
                return $this->cached;
            }
        };
        $res5 = $this->makeInvoker($api, $container, guard: $guardReplay)
            ->invoke(self::requestContext($principal), $makeCall($descriptor->contractHash));
        self::assertTrue($res5->replayed);
        self::assertSame(0, TypedEchoTool::$calls);

        // 6. Output schema violation fails with output_contract_failed.
        $res6 = $this->makeInvoker($api, $container, outputValid: false)
            ->invoke(self::requestContext($principal), $makeCall($descriptor->contractHash));
        self::assertSame(ToolsErrorCode::OutputContractFailed->value, $res6->errorCode);
        self::assertSame(1, TypedEchoTool::$calls);
    }

    /**
     * @param  class-string  $handler
     * @param  array<string, mixed>|null  $inputSchema
     */
    private static function toolApi(string $handler, ?array $inputSchema = null): Api
    {
        $api = Api::tool(
            code: 'demo.echo',
            handler: $handler,
            ability: 'demo.echo',
            inputSchema: $inputSchema ?? ['type' => 'object', 'additionalProperties' => false],
            outputSchema: ['type' => 'object'],
            sideEffect: 'read',
            idempotency: 'read-only',
        );
        $api->declaringModule = 'example/demo';

        return $api;
    }

    /**
     * @param  list<string>  $log
     */
    private function makeInvoker(
        Api $api,
        Container $container,
        bool $policyAllows = true,
        bool $inputValid = true,
        bool $outputValid = true,
        ?ToolExecutionGuard $guard = null,
        array &$log = [],
    ): GuardedToolInvoker {
        $compiled = new CompiledRegistry(
            entities: [],
            entityFields: [],
            permissions: [],
            api: [$api],
            filament: [],
            menu: [],
            routes: [],
            workflow: [],
        );
        $modules = self::createStub(ModuleRegistry::class);
        $modules->method('compiled')->willReturn($compiled);
        $modules->method('isActive')->willReturn(true);

        $policy = new class($policyAllows, $log) implements ToolPolicy
        {
            /** @param list<string> $log */
            public function __construct(private readonly bool $allow, private array &$log) {}

            public function discover(ToolDescriptor $tool, RequestContext $context): bool
            {
                return $this->allow;
            }

            public function invoke(ToolDescriptor $tool, RequestContext $context, JsonObject $arguments): bool
            {
                $this->log[] = 'policy';

                return $this->allow;
            }
        };

        $schemas = new class($inputValid, $outputValid, $log) implements ToolSchemaValidator
        {
            private int $validateCalls = 0;

            /** @param list<string> $log */
            public function __construct(private readonly bool $inputValid, private readonly bool $outputValid, private array &$log) {}

            public function admit(JsonObject $schema, string $profile): SchemaHandle
            {
                return new SchemaHandle(str_repeat('a', 64), $profile, []);
            }

            public function validate(SchemaHandle $schema, JsonValue $value): SchemaValidation
            {
                $this->validateCalls++;
                $valid = $this->validateCalls === 1 ? $this->inputValid : $this->outputValid;
                $this->log[] = $this->validateCalls === 1 ? 'validate_input' : 'validate_output';

                return new SchemaValidation($valid, []);
            }
        };

        $guard ??= new class($log) implements ToolExecutionGuard
        {
            /** @param list<string> $log */
            public function __construct(private array &$log) {}

            public function execute(ToolDescriptor $tool, RequestContext $context, ToolCall $call, Closure $effect): ToolResult
            {
                $this->log[] = 'guard';

                return $effect();
            }
        };

        $opRegistry = self::createStub(OperationRegistry::class);
        $opInvoker = self::createStub(OperationInvoker::class);

        return new GuardedToolInvoker($modules, $policy, $schemas, $guard, $container, $opInvoker, new ToolOperationResolver($opRegistry));
    }

    private static function requestContext(Principal $principal): RequestContext
    {
        $tenant = new TenantContext(new AccountRef(UuidV7::generate(), 'main', 'active', [], []));
        $meta = new InvocationMetadata('demo.echo', 'v1', 'mcp', UuidV7::generate(), null);

        return new readonly class($tenant, $principal, $meta) implements RequestContext
        {
            public function __construct(
                private TenantContext $tenant,
                private Principal $principal,
                private InvocationMetadata $metadata,
            ) {}

            public function tenant(): TenantContext
            {
                return $this->tenant;
            }

            public function principal(): Principal
            {
                return $this->principal;
            }

            public function metadata(): InvocationMetadata
            {
                return $this->metadata;
            }
        };
    }
}

enum ToolEchoMode: string
{
    case Fast = 'fast';
    case Slow = 'slow';
}

final readonly class ToolHelperService
{
    public function __construct(public string $label) {}
}

final class TypedEchoTool
{
    public static int $calls = 0;

    /** @return array<string, mixed> */
    public function handle(
        ToolRequestContext $context,
        ToolHelperService $svc,
        Principal $actor,
        string $message,
        #[Input(min: 1, max: 10)] int $count = 1,
        ToolEchoMode $mode = ToolEchoMode::Fast,
    ): array {
        self::$calls++;

        return [
            'service' => $svc->label,
            'actor' => $actor->principalId(),
            'operationKey' => $context->operationKey(),
            'contractHash' => $context->toolContractHash(),
            'message' => $message,
            'count' => $count,
            'mode' => $mode->value,
        ];
    }
}

final class LegacyEchoTool implements OperationHandler
{
    public function handle(RequestContext $context, array $input, array $parameters): array
    {
        return ['legacy' => true];
    }
}

final class UntypedArrayTool
{
    /**
     * @param  array<mixed>  $bad
     * @return array<mixed>
     */
    public function handle(array $bad): array
    {
        return $bad;
    }
}

final class MissingHandleTool {}

final class NonArrayReturnTool
{
    public function handle(): string
    {
        return 'nope';
    }
}
