<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Operations;

use Flex\Access\Principal as AccessPrincipal;
use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Foundation\Errors\Enums\CoreErrorCode;
use Flex\Foundation\Foundation\Contracts\ReferenceAdmission;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Foundation\Invocation\Data\InvocationMetadata;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Operations\Authorization\Contracts\ClientScopeAuthorizer;
use Flex\Operations\Authorization\Contracts\OperationAuthorizer;
use Flex\Operations\Authorization\Contracts\OperationFieldAuthorizer;
use Flex\Operations\Authorization\Contracts\ReplayAuthorizer;
use Flex\Operations\Definition\Data\Operation;
use Flex\Operations\Definition\Enums\OperationMode;
use Flex\Operations\Errors\Contracts\ErrorMapping;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Idempotency\Contracts\IdempotencyStore;
use Flex\Operations\Idempotency\Data\IdempotencyAttempt;
use Flex\Operations\Idempotency\Data\IdempotencyScope;
use Flex\Operations\Idempotency\Enums\IdempotencyRequirement;
use Flex\Operations\Idempotency\Internal\IdempotentOperationInvoker;
use Flex\Operations\Invocation\Contracts\OperationInvoker;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\Invocation\Data\OperationResult;
use Flex\Operations\Invocation\Internal\JsonObjectEnvelopeReader;
use Flex\Operations\Validation\Laravel\JsonCanonical;
use Flex\Operations\Validation\Laravel\SchemaProfile;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Packman\Errors\Contracts\ProblemRegistry;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class JsonCanonicalAndIdempotencyTest extends TestCase
{
    public function test_canonical_json_does_not_depend_on_the_order_of_numeric_and_text_keys(): void
    {
        $orders = [['10', '9', '1a'], ['10', '1a', '9'], ['9', '10', '1a'], ['9', '1a', '10'], ['1a', '9', '10'], ['1a', '10', '9']];
        $encoded = array_map(static fn (array $keys): string => JsonCanonical::encode(array_fill_keys($keys, 0)), $orders);

        self::assertSame(['{"10":0,"1a":0,"9":0}'], array_values(array_unique($encoded)));
        self::assertSame('{"a":{"b":1,"c":[3,1]},"z":null}', JsonCanonical::encode(['z' => null, 'a' => ['c' => [3, 1], 'b' => 1]]));
    }

    public function test_json_canonical_parses_large_primitive_arrays_linearly_and_enforces_depth_limit(): void
    {
        $json = '['.implode(',', array_fill(0, 64_000, '0')).']';
        self::assertLessThanOrEqual(SchemaProfile::MAX_PAYLOAD_BYTES, strlen($json));

        $start = hrtime(true);
        $decoded = JsonCanonical::decode($json);
        $elapsedSeconds = (hrtime(true) - $start) / 1_000_000_000;

        self::assertIsArray($decoded);
        self::assertCount(64_000, $decoded);
        self::assertLessThan(1.0, $elapsedSeconds);

        $deep = str_repeat('[', 600).'1'.str_repeat(']', 600);
        try {
            JsonCanonical::decode($deep);
            self::fail('Expected InvalidArgumentException on deeply nested JSON.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('depth', strtolower($e->getMessage()));
        }

        $reader = new JsonObjectEnvelopeReader;
        $deepReq = Request::create('/op', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $deep);
        try {
            $reader->read($deepReq);
            self::fail('Expected 422 InputEnvelopeInvalid for deeply nested body.');
        } catch (ApiError $e) {
            self::assertSame(422, $e->status);
            self::assertSame(OperationsErrorCode::InputEnvelopeInvalid->value, $e->errorCode);
        }

        $oversizeReq = Request::create('/op', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"a":"'.str_repeat('x', SchemaProfile::MAX_PAYLOAD_BYTES).'"}');
        try {
            $reader->read($oversizeReq);
            self::fail('Expected 422 InputEnvelopeInvalid for oversized body.');
        } catch (ApiError $e) {
            self::assertSame(422, $e->status);
            self::assertSame(OperationsErrorCode::InputEnvelopeInvalid->value, $e->errorCode);
        }
    }

    public function test_idempotent_invoker_never_persists_transient_or_500_failures(): void
    {
        $failCalls = 0;
        $store = new class($failCalls) implements IdempotencyStore
        {
            public function __construct(public int &$failCalls) {}

            public function begin(IdempotencyScope $scope, string $key, string $requestFingerprint, string $contractHash): IdempotencyAttempt
            {
                return new IdempotencyAttempt(
                    disposition: IdempotencyAttempt::Owner,
                    scope: $scope,
                    scopeHash: hash('sha256', 'scope'),
                    keyHash: hash('sha256', $key),
                    requestFingerprint: $requestFingerprint,
                    contractHash: $contractHash,
                    state: 'started',
                    attempt: 1,
                    leaseToken: 'lease-1',
                    leaseUntil: new \DateTimeImmutable('+30 seconds'),
                    outcomeJson: null,
                );
            }

            public function takeover(IdempotencyAttempt $attempt): IdempotencyAttempt
            {
                throw new RuntimeException('Not used.');
            }

            public function complete(IdempotencyAttempt $attempt, string $outcomeJson): void {}

            public function fail(IdempotencyAttempt $attempt, string $outcomeJson): void
            {
                $this->failCalls++;
            }

            public function prune(): int
            {
                return 0;
            }
        };

        $dataScope = new DataScope(
            deploymentId: 'default',
            accountId: '01950000-0000-7000-8000-000000000010',
            workspaceId: null,
            bindingId: 'default',
            bindingGeneration: 1,
            accountIncarnation: 'default',
            restoreEpoch: str_repeat('a', 64),
            principalKind: 'user',
            principalId: 'staff-1',
        );

        $pdoErr = new PDOException('deadlock detected');
        $pdoErr->errorInfo = ['40P01', 0, 'deadlock detected'];
        $deadlock = new QueryException('pgsql', 'UPDATE x SET y = 1', [], $pdoErr);

        $cases = [
            [new ApiError(errorCode: OperationsErrorCode::BudgetStoreUnavailable, status: 503, message: 'down', retryable: true), OperationsErrorCode::BudgetStoreUnavailable->value],
            [new ApiError(errorCode: CoreErrorCode::InternalError, status: 500, message: 'boom', retryable: false), CoreErrorCode::InternalError->value],
            [$deadlock, CoreErrorCode::InternalError->value],
        ];

        foreach ($cases as [$thrown, $expectedCode]) {
            $failCalls = 0;
            $invoker = $this->makeInvoker($thrown, $store, $dataScope);
            try {
                $invoker->invoke($this->makeInvocation($dataScope));
                self::fail('Expected exception to propagate.');
            } catch (ApiError $caught) {
                self::assertSame($expectedCode, $caught->errorCode, $caught->getMessage());
                self::assertSame(0, $failCalls, 'Transient or 5xx failure must never be persisted into sys_api_idempotency.');
            }
        }
    }

    private function makeInvoker(Throwable $thrown, IdempotencyStore $store, DataScope $dataScope): IdempotentOperationInvoker
    {
        $inner = new readonly class($thrown) implements OperationInvoker
        {
            public function __construct(private Throwable $thrown) {}

            public function invoke(OperationInvocation $invocation): OperationResult
            {
                throw $this->thrown;
            }
        };
        $conn = self::createStub(Connection::class);
        $conn->method('transaction')->willReturnCallback(static fn (\Closure $cb): mixed => $cb());

        $modules = self::createStub(ModuleRegistry::class);
        $modules->method('isActive')->willReturn(true);

        $scopes = self::createStub(DataScopeFactory::class);
        $scopes->method('forCurrentPrincipal')->willReturn($dataScope);

        $tenant = new TenantContext(new AccountRef($dataScope->accountId, 'default', 'active', [], []), boxed: true);
        $current = new readonly class($tenant) implements CurrentWorkScope
        {
            public function __construct(private TenantContext $tenant) {}

            public function assert(DataScope $scope, ?ConnectionInterface $connection = null): TenantContext
            {
                return $this->tenant;
            }
        };
        $clientScopes = self::createStub(ClientScopeAuthorizer::class);
        $clientScopes->method('allows')->willReturn(true);

        $fields = self::createStub(OperationFieldAuthorizer::class);
        $authorizer = self::createStub(OperationAuthorizer::class);
        $authorizer->method('allows')->willReturn(true);

        $replay = self::createStub(ReplayAuthorizer::class);
        $errors = new class implements ErrorMapping
        {
            public function map(Throwable $error, bool $reportUnexpected = true): ApiError
            {
                return $error instanceof ApiError
                    ? $error
                    : new ApiError(errorCode: CoreErrorCode::InternalError, status: 500, message: $error->getMessage());
            }
        };
        $problems = self::createStub(ProblemRegistry::class);
        $references = self::createStub(ReferenceAdmission::class);

        return new IdempotentOperationInvoker(
            inner: $inner,
            store: static fn (): IdempotencyStore => $store,
            connection: $conn,
            modules: $modules,
            scopes: $scopes,
            current: $current,
            clientScopes: $clientScopes,
            fields: $fields,
            authorizer: $authorizer,
            replayAuthorizer: $replay,
            errors: $errors,
            problems: $problems,
            references: $references,
        );
    }

    private function makeInvocation(DataScope $dataScope): OperationInvocation
    {
        $op = new Operation(
            module: 'flexcms/content',
            id: 'cms.page.update',
            version: 'v2',
            method: 'POST',
            path: '/pages',
            ability: 'cms.page.update',
            handler: TestNoopOperationHandler::class,
            requestSchema: new JsonDocument('{"type":"object"}'),
            responseSchema: new JsonDocument('{"type":"object"}'),
            inputRules: [],
            successStatus: 200,
            mode: OperationMode::Command,
            idempotency: IdempotencyRequirement::Required,
            contractHash: hash('sha256', 'c1'),
            effectMode: 'tenant_transactional',
            executionSupported: true,
        );
        $tenant = new TenantContext(new AccountRef($dataScope->accountId, 'default', 'active', [], []), boxed: true);
        $principal = AccessPrincipal::staff($dataScope->principalId, $dataScope->accountId);
        $reqCtx = new readonly class($tenant, $principal) implements RequestContext
        {
            public function __construct(private TenantContext $tenant, private Principal $principal) {}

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
                return new InvocationMetadata(
                    requestId: UuidV7::generate(),
                    version: 'v2',
                    operationId: 'cms.page.update',
                    method: 'POST',
                    correlationId: UuidV7::generate(),
                    accept: 'application/json',
                );
            }
        };

        return new OperationInvocation(
            operation: $op,
            context: $reqCtx,
            input: JsonDocuments::capture([]),
            parameters: [],
            idempotencyKey: 'idem-transient-1',
        );
    }
}

final class TestNoopOperationHandler implements OperationHandler
{
    public function handle(RequestContext $context, array $input, array $parameters): array
    {
        return ['ok' => true];
    }
}
