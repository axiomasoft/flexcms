<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Webhooks;

use Closure;
use Flex\Foundation\Audit\Contracts\AuditLogger;
use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Contracts\StoredWorkIssuer;
use Flex\Foundation\Context\Contracts\WorkScopeRunner;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Enums\PrincipalType;
use Flex\Foundation\Data\Contracts\DataScopeCodec;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Foundation\Invocation\Data\InvocationMetadata;
use Flex\Foundation\Messaging\Data\MessageContract;
use Flex\Foundation\Messaging\Enums\MessageClass;
use Flex\Foundation\Messaging\Enums\PiiClass;
use Flex\Foundation\Messaging\Internal\ArrayMessageContractRegistry;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Operations\Authorization\Contracts\OperationResourceAuthorizer;
use Flex\Operations\Definition\Laravel\OperationFactory;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Invocation\Contracts\ClientRequestContext;
use Flex\Operations\Invocation\Laravel\TypedOperationHandler;
use Flex\Operations\Pagination\Contracts\CursorCodec;
use Flex\Operations\Validation\Laravel\JsonCanonical;
use Flex\Webhooks\Contracts\WebhookPayloadProjector;
use Flex\Webhooks\Contracts\WebhookSubscriptionStore;
use Flex\Webhooks\Data\WebhookSubscription;
use Flex\Webhooks\Data\WebhookTopic;
use Flex\Webhooks\Internal\WebhookManagement;
use Flex\Webhooks\Internal\WebhookReplay;
use Flex\Webhooks\Internal\WebhookTopicCatalogue;
use Flex\Webhooks\Laravel\WebhookOperation;
use Flex\Webhooks\Laravel\WebhookOperationDeclarations;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use ReflectionClass;

final class WebhookOperationTypedTest extends TestCase
{
    /** @var array<string, string> Captured before CA-15 migration on d7d90c9e. */
    private const array EXPECTED_HASHES = [
        'webhook-subscriptions.list' => '13b7d6672287a63743a7b8df00a29c2ca43cd404dc945483d9644cb267cfd14b',
        'webhook-subscriptions.create' => 'bfecaf3ca6e82e610685d7b509a2a264c2d7d09ee0d852bbeabf742c2fa9198d',
        'webhook-subscriptions.update' => 'fa0c459b72b619333b30a6523644cbe47810fd87d5d5275b2be1f2d59e517497',
        'webhook-subscriptions.disable' => 'b5eca0940bec49645a06385d1c64de094b3fcd80ef1904ff5987f03f275fb718',
        'webhook-deliveries.list' => '13e2d22bb7ebedff55d69b9c357a15f602fca6eaaf2ccd8aa782be30bed4805a',
        'webhook-deliveries.range-replay' => '81fe4465a13353fe2e4a45f8a07a713823b9c5dabb7bb48376ed74563edd4276',
        'webhook-deliveries.show' => 'afa56f929a18e279812332eeaca4752881146e60293b93013926b0376d9495eb',
        'webhook-deliveries.attempts' => '0daa71e7f1333984f9c6e616997906205082d213beff5d74c1038b6538e77a0e',
        'webhook-deliveries.replay' => '0c6e6e6e2372a2864842a76be9d61c21ea1f3e8d85ca4fc21202e60f2dacc4cc',
    ];

    public function test_contract_hashes_are_unchanged_and_handler_uses_typed_signature(): void
    {
        $actual = [];
        foreach (WebhookOperationDeclarations::all() as $api) {
            $api->declaringModule = 'flexcms/webhooks';
            $op = OperationFactory::fromDeclaration($api);
            $actual[$op->id] = $op->contractHash;
        }

        self::assertSame(self::EXPECTED_HASHES, $actual);

        $ref = new ReflectionClass(WebhookOperation::class);
        self::assertFalse($ref->implementsInterface(OperationHandler::class));
        self::assertTrue($ref->implementsInterface(OperationResourceAuthorizer::class));
    }

    public function test_dispatch_via_typed_operation_handler_covers_list_create_disable_deliveries_and_403(): void
    {
        $accountId = UuidV7::generate();
        $principalId = UuidV7::generate();
        $scope = new DataScope(
            deploymentId: UuidV7::generate(),
            accountId: $accountId,
            workspaceId: null,
            bindingId: UuidV7::generate(),
            bindingGeneration: 1,
            accountIncarnation: str_repeat('a', 64),
            restoreEpoch: str_repeat('0', 64),
            principalKind: 'user',
            principalId: $principalId,
        );

        $scopes = self::createStub(DataScopeFactory::class);
        $scopes->method('forCurrentPrincipal')->willReturn($scope);

        $runner = new class implements WorkScopeRunner
        {
            public function run(DataScope $scope, Closure $work): mixed
            {
                return $work(new TenantContext(new AccountRef($scope->accountId, 'main', 'active', [], [])));
            }
        };

        $disabledArgs = [];
        $store = self::createMock(WebhookSubscriptionStore::class);
        $store->expects(self::once())
            ->method('create')
            ->with(
                $scope,
                self::callback(static fn (WebhookSubscription $sub): bool => $sub->topic === 'demo.event'
                    && $sub->topicVersion === 1
                    && $sub->endpointUrl === 'https://example.test/hook'
                    && $sub->keyRefs === ['k1', 'k2']),
                false,
                false,
            )
            ->willReturnCallback(static fn (DataScope $_, WebhookSubscription $sub): WebhookSubscription => $sub);
        $store->expects(self::once())
            ->method('disable')
            ->with($scope, 'sub-42', 7)
            ->willReturnCallback(function () use (&$disabledArgs): WebhookSubscription {
                $now = new \DateTimeImmutable('2027-01-01T00:00:00Z');
                $disabledArgs[] = 'called';

                return new WebhookSubscription('sub-42', 8, 'v2', 'demo.event', 1, 'https://example.test/hook', 'disabled', 'none', ['k1'], $now, $now);
            });

        $builder = self::createStub(Builder::class);
        $builder->method('where')->willReturnSelf();
        $builder->method('oldest')->willReturnSelf();
        $builder->method('orderBy')->willReturnSelf();
        $builder->method('limit')->willReturnSelf();
        $builder->method('get')->willReturn(new Collection([]));

        $conn = self::createStub(Connection::class);
        $conn->method('table')->willReturn($builder);

        $current = self::createStub(CurrentWorkScope::class);
        $current->method('assert')->willReturn(new TenantContext(new AccountRef($accountId, 'main', 'active', [], [])));

        $cursors = self::createStub(CursorCodec::class);
        $management = new WebhookManagement($conn, $current, $cursors);
        $contract = new MessageContract(
            name: 'demo.event',
            version: 1,
            class: MessageClass::IntegrationEvent,
            owner: 'example/demo',
            maxPiiClass: PiiClass::None,
            channel: 'demo.events',
        );
        $topicSchema = ['id' => 'string'];
        $topic = new WebhookTopic(
            name: 'demo.event',
            version: 1,
            major: 'v2',
            schema: $topicSchema,
            schemaHash: hash('sha256', JsonCanonical::encode($topicSchema)),
            piiClass: 'none',
            projectorService: 'demo.projector',
        );
        $projector = self::createStub(WebhookPayloadProjector::class);
        $topics = new WebhookTopicCatalogue(new ArrayMessageContractRegistry([$contract]), [$topic], ['demo.projector' => $projector]);
        $clock = self::createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new \DateTimeImmutable('2027-01-01T00:00:00Z'));
        $gate = self::createStub(Gate::class);
        $gate->method('forUser')->willReturnSelf();
        $gate->method('allows')->willReturn(false);
        $replay = new WebhookReplay(
            $conn,
            $current,
            $topics,
            $clock,
            $cursors,
            self::createStub(AuditLogger::class),
            self::createStub(StoredWorkIssuer::class),
            self::createStub(DataScopeCodec::class),
        );

        $operation = new WebhookOperation(
            $scopes,
            $runner,
            $store,
            $management,
            $replay,
            $topics,
            $gate,
            $clock,
        );

        $container = new Container;
        $container->instance(WebhookOperation::class, $operation);
        $resolved = TypedOperationHandler::resolve($container, WebhookOperation::class);
        self::assertInstanceOf(TypedOperationHandler::class, $resolved);

        $principal = self::createStub(Principal::class);
        $principal->method('principalId')->willReturn($principalId);
        $principal->method('principalType')->willReturn(PrincipalType::User);
        $tenant = new TenantContext(new AccountRef($accountId, 'main', 'active', [], []));

        // Non-ClientRequestContext is rejected with 403.
        $nonClient = self::requestContext($tenant, $principal, 'webhook-subscriptions.list', client: false);
        try {
            $resolved->handle($nonClient, [], []);
            self::fail('Expected 403 AccessDenied for non-ClientRequestContext.');
        } catch (ApiError $e) {
            self::assertSame(403, $e->status);
        }

        // List subscriptions.
        $listCtx = self::requestContext($tenant, $principal, 'webhook-subscriptions.list', client: true);
        self::assertSame(['items' => []], $resolved->handle($listCtx, [], []));

        // Create subscription with typed topic, topic_version, endpoint_url, and key_refs array.
        $createCtx = self::requestContext($tenant, $principal, 'webhook-subscriptions.create', client: true);
        $created = $resolved->handle($createCtx, [
            'topic' => 'demo.event',
            'topic_version' => 1,
            'endpoint_url' => 'https://example.test/hook',
            'key_refs' => ['k1', 'k2'],
        ], []);
        self::assertSame('demo.event', $created['topic']);
        self::assertSame(2, $created['key_ref_count']);

        // List deliveries with optional status, subscription_id, cursor=null, limit.
        $deliveriesCtx = self::requestContext($tenant, $principal, 'webhook-deliveries.list', client: true);
        $deliveries = $resolved->handle($deliveriesCtx, [
            'status' => 'pending',
            'subscription_id' => 'sub-42',
            'limit' => 25,
        ], []);
        self::assertSame([], $deliveries['items']);

        // Disable subscription with path param id + expected_revision.
        $disableCtx = self::requestContext($tenant, $principal, 'webhook-subscriptions.disable', client: true);
        $disabled = $resolved->handle($disableCtx, ['expected_revision' => 7], ['id' => 'sub-42']);
        self::assertSame('disabled', $disabled['status']);
        self::assertSame(8, $disabled['revision']);
        self::assertSame(['called'], $disabledArgs);
    }

    private static function requestContext(TenantContext $tenant, Principal $principal, string $operationId, bool $client): RequestContext
    {
        $meta = new InvocationMetadata(
            requestId: UuidV7::generate(),
            version: 'v2',
            operationId: $operationId,
            method: 'http',
        );

        if ($client) {
            return new readonly class($tenant, $principal, $meta) implements ClientRequestContext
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

                public function clientId(): string
                {
                    return 'client-1';
                }
            };
        }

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
