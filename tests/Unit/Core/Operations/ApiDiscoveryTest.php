<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Operations;

use Flex\Access\Principal;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Foundation\Invocation\Data\InvocationMetadata;
use Flex\Foundation\Invocation\Enums\OperationAudience;
use Flex\Operations\Authorization\Contracts\OperationAuthorizer;
use Flex\Operations\Authorization\Contracts\PrincipalResolver;
use Flex\Operations\Authorization\Laravel\DefaultClientScopeAuthorizer;
use Flex\Operations\Definition\Contracts\OperationRegistry;
use Flex\Operations\Definition\Data\Operation;
use Flex\Operations\Definition\Enums\DiscoveryMode;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Internal\Http\DiscoveryController;
use Flex\Operations\Invocation\Contracts\ClientRequestContext;
use Flex\Operations\Invocation\Contracts\ContextResolver;
use Flex\Operations\Invocation\Contracts\EffectiveCapabilities;
use Flex\Operations\Invocation\Internal\CapabilityResolver;
use Flex\Operations\Invocation\Internal\ResolvedContext;
use Flex\Operations\Invocation\Laravel\OperationContextResolver;
use Flex\Operations\Laravel\Support\ApiOptions;
use Flex\Operations\OpenApi\Contracts\OpenApiDocuments;
use Flex\Operations\Pagination\Laravel\OrderingFactory;
use Flex\Operations\Testing\CatalogueModuleFixture;
use Flex\Operations\Versioning\Internal\ApiProfileFactory;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Packman\Modules\Data\Compiler\CompiledRegistry;
use PHPUnit\Framework\TestCase;

final class ApiDiscoveryTest extends TestCase
{
    public function test_ordering_catalogue_ignores_absent_pagination_and_merges_equivalent_versions(): void
    {
        $descending = JsonDocuments::capture([
            'ordering' => 'notes.v1', 'direction' => 'desc', 'fields' => ['score', 'id'], 'types' => ['int', 'string'], 'unique' => 'id',
        ]);
        $operations = [
            self::operation('notes.list', [], pagination: $descending),
            self::operation('notes.show', []),
            self::operation('notes.export', [], pagination: $descending),
            self::operation('archive.list', [], pagination: JsonDocuments::capture([
                'ordering' => 'archive.v1', 'direction' => 'asc', 'fields' => ['id'], 'types' => ['string'], 'unique' => 'id',
            ])),
        ];
        $registry = OrderingFactory::fromOperations($operations);
        self::assertNull($registry->find('notes.show'));
        self::assertSame(['direction' => 'desc', 'fields' => ['score', 'id'], 'types' => ['int', 'string']], $registry->find('notes.v1'));
        self::assertSame('{"archive.v1":{"direction":"asc","fields":["id"],"types":["string"]},"notes.v1":{"direction":"desc","fields":["score","id"],"types":["int","string"]}}', $registry->canonicalBytes());
        self::assertSame($registry->canonicalBytes(), OrderingFactory::fromOperations(array_reverse($operations))->canonicalBytes());
    }

    public function test_ordering_catalogue_rejects_invalid_descriptors_and_conflicting_versions(): void
    {
        $valid = ['ordering' => 'notes.v1', 'direction' => 'asc', 'fields' => ['score', 'id'], 'types' => ['int', 'string'], 'unique' => 'id'];
        $first = self::operation('notes.list', [], pagination: JsonDocuments::capture($valid));
        $tie = 'Operation [notes.export] ordering must end with a unique tie-breaker.';
        $fields = 'Operation [notes.export] ordering fields are invalid.';
        foreach ([
            [['unique' => 'score'] + $valid, $tie],
            [['types' => ['int']] + $valid, $tie],
            [['direction' => 'sideways'] + $valid, $tie],
            [['fields' => ['id', 'id']] + $valid, $fields],
            [['types' => ['date', 'string']] + $valid, $fields],
            [['direction' => 'desc'] + $valid, 'Ordering version [notes.v1] conflicts.'],
            [['not a map'], 'JSON map keys must be strings.'],
        ] as [$pagination, $message]) {
            try {
                OrderingFactory::fromOperations([$first, self::operation('notes.export', [], pagination: JsonDocuments::capture($pagination))]);
                self::fail('Invalid ordering accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }
    }

    public function test_local_cursor_uses_the_same_field_order_and_validation_as_the_catalogue(): void
    {
        $registry = OrderingFactory::forCursor(operationId: 'notes.list', ordering: 'notes.v1', fields: ['score' => 'int', 'id' => 'string'], unique: 'id', direction: 'desc');
        self::assertSame('{"notes.v1":{"direction":"desc","fields":["score","id"],"types":["int","string"]}}', $registry->canonicalBytes());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Operation [notes.list] ordering must end with a unique tie-breaker.');
        OrderingFactory::forCursor(operationId: 'notes.list', ordering: 'notes.v1', fields: ['score' => 'int', 'id' => 'string'], unique: 'score');
    }

    public function test_authenticated_discovery_rejects_anonymous_index_and_document_before_projection(): void
    {
        $principals = self::createStub(PrincipalResolver::class);
        $principals->method('resolve')->willReturn(null);
        $documents = $this->createMock(OpenApiDocuments::class);
        $documents->expects(self::never())->method('publicDocument');
        $controller = new DiscoveryController(
            self::options(DiscoveryMode::Authenticated),
            self::createStub(EffectiveCapabilities::class),
            $documents,
            new OperationContextResolver($principals, self::createStub(ContextResolver::class)),
        );

        foreach ([$controller->root(...), $controller->openapi(...)] as $entry) {
            try {
                $entry(Request::create('/api'));
                self::fail('Discovery requires a verified caller.');
            } catch (ApiError $exception) {
                self::assertSame(401, $exception->status);
            }
        }
    }

    public function test_capabilities_require_a_verified_client_and_filter_all_contributors_before_disclosing_a_shared_capability(): void
    {
        $registry = self::createStub(OperationRegistry::class);
        $registry->method('all')->willReturn([
            self::operation('notes.list', ['notes.v2', 'shared.v2']),
            self::operation('notes.manage', ['admin.v2', 'shared.v2'], OperationAudience::Admin),
            self::operation('notes.export', ['export.v2'], scope: 'notes.export'),
            self::operation('notes.private', ['private.v2']),
        ]);
        $options = self::options(DiscoveryMode::Public);
        $principal = Principal::apiKey('reader', 'tenant', ['notes.read']);
        $principals = self::createStub(PrincipalResolver::class);
        $principals->method('resolve')->willReturn($principal);
        $contexts = self::createStub(ContextResolver::class);
        $contexts->method('resolve')->willReturn(new ResolvedContext(
            new TenantContext(new AccountRef('tenant', 'default', 'active', [], [])),
            $principal,
            new InvocationMetadata('request', 'v2', '', 'GET'),
        ));
        $authorizer = self::createStub(OperationAuthorizer::class);
        $authorizer->method('allows')->willReturnCallback(static function (Operation $operation, RequestContext $context): bool {
            self::assertInstanceOf(ClientRequestContext::class, $context);
            self::assertSame('client', $context->clientId());
            self::assertSame($operation->id, $context->metadata()->operationId);

            return $operation->id !== 'notes.private';
        });
        $modules = new CatalogueModuleFixture(CompiledRegistry::empty());
        $capabilities = new CapabilityResolver(
            $modules, $options, new ApiProfileFactory($registry, $options),
            new OperationContextResolver($principals, $contexts),
            new DefaultClientScopeAuthorizer, $authorizer,
        );
        $request = Request::create('/api/v2/capabilities');
        try {
            $capabilities->effective($request);
            self::fail('The principal alone does not establish a client.');
        } catch (ApiError $exception) {
            self::assertSame(401, $exception->status);
        }

        $request->attributes->set('flex.client_id', 'client');
        $rows = $capabilities->effective($request);
        self::assertSame(['notes.v2'], array_column($rows, 'id'));
        self::assertTrue($rows[0]['enabled']);
        $modules->enabled = false;
        self::assertFalse($capabilities->effective($request)[0]['enabled']);
        self::assertSame(['tenant', 'tenant'], $modules->visitedAccounts);
    }

    private static function options(DiscoveryMode $mode): ApiOptions
    {
        $config = require dirname(__DIR__, 4).'/core/operations/config/flex-operations.php';
        self::assertIsArray($config);
        $config['discovery'] = $mode->value;

        return ApiOptions::fromArray($config);
    }

    /** @param list<string> $capabilities */
    private static function operation(
        string $id,
        array $capabilities,
        OperationAudience $audience = OperationAudience::Public,
        string $scope = 'notes.read',
        ?JsonDocument $pagination = null,
    ): Operation {
        return new Operation(
            module: 'example/notes',
            id: $id,
            version: 'v2',
            method: 'GET',
            path: '/'.$id,
            ability: $id,
            handler: OperationHandler::class,
            requestSchema: new JsonDocument('{}'),
            responseSchema: new JsonDocument('{}'),
            inputRules: [],
            successStatus: 200,
            requiredScopes: [$scope],
            pagination: $pagination,
            capabilities: $capabilities,
            audience: $audience,
        );
    }
}
