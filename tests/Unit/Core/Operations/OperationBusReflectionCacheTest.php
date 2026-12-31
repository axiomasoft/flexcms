<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Operations;

use Flex\Access\Principal as AccessPrincipal;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Foundation\Invocation\Data\InvocationMetadata;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Operations\Bus\BusInTransactionGuard;
use Flex\Operations\Bus\BusTransport;
use Flex\Operations\Bus\CompiledTopologyRouteResolver;
use Flex\Operations\Definition\Data\Operation;
use Flex\Operations\Definition\Enums\OperationMode;
use Flex\Operations\Exceptions\BusInTransactionException;
use Flex\Operations\Idempotency\Enums\IdempotencyRequirement;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\Invocation\Data\OperationResult;
use Flex\Operations\OperationBus;
use Flex\Sdk\Attributes\AllowInTransaction;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;

#[AllowInTransaction(reason: 'unit test')]
final class CachedAllowInTxHandler implements OperationHandler
{
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {
        return ['ok' => true];
    }
}

final class CachedStandardHandler implements OperationHandler
{
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {
        return ['ok' => true];
    }
}

final class OperationBusReflectionCacheTest extends TestCase
{
    public function test_attribute_lookup_cache_preserves_allow_and_deny_semantics_across_repeated_dispatches(): void
    {
        OperationBus::clearAttributeCache();

        $conn = self::createStub(ConnectionInterface::class);
        $conn->method('transactionLevel')->willReturn(1);

        $transport = self::createStub(BusTransport::class);
        $transport->method('dispatch')->willReturn(new OperationResult(JsonDocuments::capture(['ok' => true])));

        $bus = new OperationBus(
            routes: new CompiledTopologyRouteResolver([
                'test.allowed' => 'local',
                'test.denied' => 'local',
            ]),
            localTransport: $transport,
            transactionGuard: new BusInTransactionGuard(static fn (): array => [$conn], 'classic'),
        );

        $tenant = UuidV7::generate();
        $exec = new ExecutionContext(
            installationId: UuidV7::generate(),
            tenantId: $tenant,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($tenant, 'site', UuidV7::generate()),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: UuidV7::generate(),
        );

        $allowed = $this->invocation('test.allowed', CachedAllowInTxHandler::class, $tenant);
        $denied = $this->invocation('test.denied', CachedStandardHandler::class, $tenant);

        for ($i = 0; $i < 5; $i++) {
            $res = $bus->dispatch($allowed, $exec);
            self::assertSame(['ok' => true], JsonDocuments::array($res->data));

            try {
                $bus->dispatch($denied, $exec);
                self::fail('Expected BusInTransactionException.');
            } catch (BusInTransactionException $e) {
                self::assertSame('bus_in_transaction', $e->errorCode);
            }
        }

        OperationBus::clearAttributeCache();
        self::assertSame(['ok' => true], JsonDocuments::array($bus->dispatch($allowed, $exec)->data));
    }

    /**
     * @param  class-string<OperationHandler>  $handler
     */
    private function invocation(string $operationId, string $handler, string $tenantId): OperationInvocation
    {
        $op = new Operation(
            module: 'flexcms/test',
            id: $operationId,
            version: 'v2',
            method: 'POST',
            path: '/'.$operationId,
            ability: $operationId,
            handler: $handler,
            requestSchema: new JsonDocument('{"type":"object"}'),
            responseSchema: new JsonDocument('{"type":"object"}'),
            inputRules: [],
            successStatus: 200,
            mode: OperationMode::Command,
            idempotency: IdempotencyRequirement::Optional,
        );

        $principal = AccessPrincipal::staff(UuidV7::generate(), $tenantId);
        $tenant = new TenantContext(new AccountRef($tenantId, 'default', 'active', [], []), boxed: true);

        $ctx = new readonly class($tenant, $principal, $operationId) implements RequestContext
        {
            public function __construct(
                private TenantContext $tenant,
                private Principal $principal,
                private string $operationId,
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
                return new InvocationMetadata(
                    requestId: UuidV7::generate(),
                    version: 'v2',
                    operationId: $this->operationId,
                    method: 'POST',
                    correlationId: UuidV7::generate(),
                    accept: 'application/json',
                );
            }
        };

        return new OperationInvocation(
            operation: $op,
            context: $ctx,
            input: JsonDocuments::capture([]),
            parameters: [],
            idempotencyKey: null,
        );
    }
}
