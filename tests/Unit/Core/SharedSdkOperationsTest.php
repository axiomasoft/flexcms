<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use Closure;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\ExposeWire;
use Flex\Sdk\Attributes\FromQuery;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HitlPolicy;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;
use Flex\Sdk\ValueObjects\UuidV7;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class SharedSdkOperationsTest extends TestCase
{
    private const string OWNER = '01950000-0000-7000-8000-000000000001';

    private const string SCOPE = '01950000-0000-7000-8000-000000000002';

    public function test_a_single_declaration_can_expose_multiple_transports_with_independent_guards(): void
    {
        $handler = new ReflectionClass(ArchiveRecord::class);
        $operation = $handler->getAttributes(Operation::class)[0]->newInstance();
        $rest = $handler->getAttributes(ExposeRest::class)[0]->newInstance();
        $wire = $handler->getAttributes(ExposeWire::class)[0]->newInstance();
        $mcp = $handler->getAttributes(ExposeMcp::class)[0]->newInstance();

        $operation->assertExposures($rest, $wire, $mcp);
        self::assertTrue($operation->hitl->requiresConfirmation());
        self::assertTrue($operation->idempotency->requiresKey());
        self::assertSame(604_800, $operation->idempotency->retentionSeconds());
        self::assertSame(86_400, IdempotencyPolicy::REQUIRED_JCS_24H->retentionSeconds());
        self::assertSame(2_592_000, IdempotencyPolicy::REQUIRED_JCS_30D->retentionSeconds());
        self::assertNull(IdempotencyPolicy::OPTIONAL->retentionSeconds());
        self::assertSame(201, $rest->successStatus);
        self::assertTrue($wire->allowsCaller('sales'));
        self::assertFalse($wire->allowsCaller('other'));
        self::assertSame('files.archive.history.edit', $handler->getAttributes(RequiresPermission::class)[0]->newInstance()->permissionKey);
        self::assertSame('app:files', $handler->getAttributes(RequiresEntitlement::class)[0]->newInstance()->appSlot);
        self::assertSame('recordId', $handler->getProperty('id')->getAttributes(FromRoute::class)[0]->newInstance()->name);
        self::assertSame('filter.since', $handler->getProperty('since')->getAttributes(FromQuery::class)[0]->newInstance()->name);
    }

    public function test_context_keeps_verified_identity_and_calculates_only_the_remaining_monotonic_budget(): void
    {
        $context = self::context();
        self::assertSame([self::OWNER, self::SCOPE], $context->visibleScopeIds);
        self::assertSame(['app:files', 'plan:basic'], $context->licensedAppSlots);
        self::assertTrue($context->hasLicensedAppSlot('app:files'));
        self::assertFalse($context->hasLicensedAppSlot('app:missing'));
        self::assertSame(9, $context->remainingBudgetMs(1));
        self::assertSame(0, $context->remainingBudgetMs(11_000_000));
        self::assertFalse($context->isExpired(9_999_999));
        self::assertTrue($context->isExpired(10_000_000));
        self::assertFalse(OperationContext::isValidIdempotencyKey("key\n"));
    }

    /** @return iterable<string, array{Closure(): mixed}> */
    public static function invalidDeclarations(): iterable
    {
        yield 'mutation without key policy' => [static fn (): Operation => new Operation('files.save', mutation: true)];
        yield 'required key on read' => [static fn (): Operation => new Operation('files.read', idempotency: IdempotencyPolicy::REQUIRED_JCS_24H)];
        yield 'confirmation on read' => [static fn (): Operation => new Operation('files.read', hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE)];
        yield 'missing budget' => [static fn (): Operation => new Operation('files.read', defaultTimeoutMs: 200)];
        yield 'unsafe timeout' => [static fn (): Operation => new Operation('files.read', defaultTimeoutMs: 120_001)];
        yield 'unsupported path depth' => [static fn (): ExposeWire => new ExposeWire('/internal/v1/archive/files/history/version/read', ['sales'])];
        yield 'caller repeated' => [static fn (): ExposeWire => new ExposeWire('/internal/v1/files/archive/store', ['sales', 'sales'])];
        yield 'receiver exhausts budget' => [static fn (): ExposeWire => new ExposeWire('/internal/v1/files/archive/store', ['sales'], minReceiverBudgetMs: 201)];
        yield 'mutation over GET' => [static fn () => (new Operation('files.save', true, IdempotencyPolicy::OPTIONAL))->assertExposures(rest: new ExposeRest(HttpMethod::GET, '/public'))];
        yield 'mixed versions' => [static fn () => (new Operation('files.read'))->assertExposures(rest: new ExposeRest(HttpMethod::GET, '/public', 'v2'))];
        yield 'private URL' => [static fn (): ExposeRest => new ExposeRest(HttpMethod::GET, '/internal/v1/files')];
        yield 'traversal' => [static fn (): ExposeRest => new ExposeRest(HttpMethod::GET, '/public/../internal')];
        yield 'dot requires explicit binding' => [static fn (): ExposeMcp => new ExposeMcp('files.save', 'Save a file')];
        yield 'tool name mismatch' => [static fn () => (new Operation('files.read'))->assertExposures(mcp: new ExposeMcp('files.other', 'Read', useOperationId: true))];
        yield 'contradictory hints' => [static fn (): ExposeMcp => new ExposeMcp('files_save', 'Save', true, true)];
        yield 'unsupported permission depth' => [static fn (): RequiresPermission => new RequiresPermission('files.archive.history.version.save')];
        yield 'seat without app' => [static fn (): RequiresEntitlement => new RequiresEntitlement('files.archive.enabled', requiresUserSeat: true)];
        yield 'invalid app slot' => [static fn (): RequiresEntitlement => new RequiresEntitlement(appSlot: 'app:files:archive')];
        yield 'invalid route key' => [static fn (): FromRoute => new FromRoute('filter.since')];
        yield 'unverified caller' => [static fn (): OperationContext => self::context(caller: null)];
        yield 'scope outside visibility' => [static fn (): OperationContext => self::context(visible: [self::OWNER])];
        yield 'invalid scope path' => [static fn (): OperationContext => self::context(path: 'tenant..item')];
        yield 'invalid clock' => [static fn (): int => self::context()->remainingBudgetMs(-1)];
    }

    /** @param Closure(): mixed $declaration */
    #[DataProvider('invalidDeclarations')]
    public function test_inconsistent_boundary_fields_are_rejected(Closure $declaration): void
    {
        $this->expectException(InvalidArgumentException::class);
        $declaration();
    }

    /** @param list<string> $visible */
    private static function context(?string $caller = 'sales', array $visible = [self::SCOPE, self::OWNER, self::SCOPE], string $path = 'tenant.archive'): OperationContext
    {
        return new OperationContext(
            appId: 'files',
            accountId: UuidV7::fromString(self::OWNER),
            activeScopeId: UuidV7::fromString(self::SCOPE),
            scopeMode: 'single',
            visibleScopeIds: $visible,
            actorId: UuidV7::fromString(self::OWNER),
            activeRoleId: null,
            scopePath: $path,
            licensedAppSlots: ['plan:basic', 'app:files', 'app:files'],
            policyEpoch: 0,
            operationId: UuidV7::fromString(self::OWNER),
            idempotencyKey: 'files:archive',
            traceparent: '00-'.str_repeat('a', 32).'-'.str_repeat('b', 16).'-01',
            deadline: 10_000_000,
            channel: 'wire',
            callerApp: $caller,
        );
    }
}

#[Operation('files.archive.save', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_7D, hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE)]
#[ExposeRest(HttpMethod::POST, '/files/{recordId}', successStatus: 201)]
#[ExposeWire('/internal/v1/files/archive/history/save', ['sales'])]
#[ExposeMcp('files_archive_save', 'Move a document into the archive.')]
#[RequiresPermission('files.archive.history.edit', resourceParam: 'id')]
#[RequiresEntitlement(featureKey: 'files.archive.enabled', appSlot: 'app:files', requiresUserSeat: true)]
final readonly class ArchiveRecord
{
    public function __construct(
        #[FromRoute('recordId')] public string $id,
        #[FromQuery('filter.since')] public string $since,
    ) {}
}
