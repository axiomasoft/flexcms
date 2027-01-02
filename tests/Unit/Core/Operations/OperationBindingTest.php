<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Operations;

use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Foundation\Invocation\Attributes\OperationSchema;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Foundation\Invocation\Data\OperationBinding;
use Flex\Foundation\Invocation\Enums\OperationAudience;
use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Flex\Foundation\Modules\Contracts\WithOperations;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use Flex\Foundation\Modules\Discovery\ModuleInventory;
use Flex\Operations\Definition\Internal\OperationRegistry;
use Flex\Operations\Definition\Laravel\OperationFactory;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Idempotency\Enums\IdempotencyRequirement;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\Laravel\Support\ApiOptions;
use Flex\Operations\Testing\CatalogueModuleFixture;
use Flex\Operations\Versioning\Internal\ApiProfileFactory;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;
use InvalidArgumentException;
use LogicException;
use Packman\Errors\Enums\UnavailabilityReason;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Compiler\CompiledRegistry;
use Packman\Modules\Data\Extenders\Api;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class OperationBindingTest extends TestCase
{
    public function test_compiled_policy_survives_scalar_storage_and_only_supplies_a_missing_deadline(): void
    {
        $binding = OperationBinding::read(ArchiveHandler::class);
        $data = $binding->toArray();
        CompiledRegistryStore::assertScalarSafe($data);
        $restored = OperationBinding::fromArray($data);
        self::assertSame($data, $restored->toArray());

        $operation = OperationFactory::fromBinding($restored, 'example/archive');
        self::assertSame(OperationAudience::Admin, $operation->audience);
        self::assertSame(IdempotencyRequirement::Required, $operation->idempotency);
        self::assertSame(604_800, $operation->idempotencyRetentionSeconds);
        self::assertSame(750, $operation->defaultTimeoutMs);
        self::assertFalse($operation->mcp);
        self::assertSame(['type' => 'string'], JsonDocuments::map($operation->requestSchema)['properties']['name'] ?? null);

        $context = self::createStub(RequestContext::class);
        $initial = new OperationInvocation($operation, $context, JsonDocuments::capture([]), [], 'key');
        $timed = $initial->withDefaultDeadline(10_000_000);
        self::assertSame(760_000_000, $timed->deadlineMonotonicNs);
        self::assertSame($timed, $timed->withDefaultDeadline(100_000_000));
        self::assertNull($initial->deadlineMonotonicNs);
    }

    public function test_permissions_validation_and_mcp_admission_change_the_individual_contract_hash(): void
    {
        $base = OperationBinding::read(ArchiveHandler::class)->toArray();
        $hash = static fn (OperationBinding $binding): string => OperationFactory::fromBinding($binding, 'example/archive')->contractHash;

        $exposed = $base;
        $exposed['mcp'] = get_object_vars(new ExposeMcp('Save the item', 'archive.item.save', useOperationId: true));
        $exposed['schema']['mcpCategory'] = 'draft';
        self::assertNotSame($hash(OperationBinding::fromArray($base)), $hash(OperationBinding::fromArray($exposed)));

        foreach ([
            ['permission', 'permissionKey', 'archive.item.manage'],
            ['schema', 'mcpCategory', 'publish'],
            ['schema', 'audience', 'public'],
            ['schema', 'capabilities', ['archive.v2']],
            ['schema', 'inputRules', ['name' => ['required', 'string', 'max:20']]],
            ['operation', 'defaultTimeoutMs', 2_500],
            ['operation', 'idempotency', IdempotencyPolicy::REQUIRED_JCS_30D->value],
            ['mcp', 'destructiveHint', true],
        ] as [$section, $key, $value]) {
            $changed = $exposed;
            $changed[$section][$key] = $value;
            self::assertNotSame($hash(OperationBinding::fromArray($exposed)), $hash(OperationBinding::fromArray($changed)), $key);
        }
    }

    public function test_compiled_profile_and_runtime_share_one_mixed_catalogue_and_live_activation_stays_separate(): void
    {
        $api = Api::operation('notes.list', 'GET', '/notes', ArchiveHandler::class, 'notes.item.read', [], [], version: 'v2')->asQuery();
        $api->declaringModule = 'example/notes';
        $api->capabilities = ['notes.v2'];
        $modules = new CatalogueModuleFixture(new CompiledRegistry([], [], [], [$api], [], [], [], []));
        $discoverer = new ModuleDiscoverer(new ModuleInventory(bundled: [new ArchiveModule]));
        $registry = new OperationRegistry($modules, discoverer: $discoverer);
        $config = require dirname(__DIR__, 4).'/core/operations/config/flex-operations.php';
        self::assertIsArray($config);
        $options = ApiOptions::fromArray($config);
        $profiles = new ApiProfileFactory($registry, $options);
        $profile = $profiles->make();

        self::assertSame(['archive.item.save', 'notes.list'], array_column($profile->operations, 'id'));
        self::assertNotSame($registry->fingerprint(), (new OperationRegistry($modules))->fingerprint());
        self::assertNull($registry->find('v2', 'archive.item.refresh'));
        self::assertNull($registry->find('v1', 'archive.item.save'));
        self::assertTrue($profiles->effective($profile, ['example/notes' => true])[0]->enabled);
        self::assertSame([], $profiles->effective($profile, ['example/notes' => true], knownIds: []));
        self::assertSame(UnavailabilityReason::CapabilityUnavailable->value, $profiles->effective($profile, [])[0]->reason);
        self::assertSame(UnavailabilityReason::CapabilityDisabled->value, $profiles->effective($profile, ['example/notes' => false])[0]->reason);
        self::assertSame(UnavailabilityReason::AccessDenied->value, $profiles->effective($profile, ['example/notes' => true], deniedIds: ['notes.v2'])[0]->reason);
        self::assertSame([], $modules->visitedAccounts);

        // A new scope sees a changed registry. The already-built request
        // keeps the exact objects and contract used for its first dispatch.
        $modules->registry = CompiledRegistry::empty();
        self::assertSame($profile, $profiles->make());
        self::assertSame($profile->operations[1], $registry->find('v2', 'notes.list'));
        self::assertNull((new OperationRegistry($modules, discoverer: $discoverer))->find('v2', 'notes.list'));
    }

    public function test_indexed_routes_prefer_literals_and_hashes_ignore_the_order_of_declarations(): void
    {
        $template = Api::operation('notes.get', 'GET', '/notes/{id}', ArchiveHandler::class, 'notes.item.read', [], [], version: 'v2')->asQuery();
        $literal = Api::operation('notes.latest', 'GET', '/notes/latest', ArchiveHandler::class, 'notes.item.read', [], [], version: 'v2')->asQuery();
        $literal->declaringModule = $template->declaringModule = 'example/notes';
        $forward = new OperationRegistry(new CatalogueModuleFixture(new CompiledRegistry([], [], [], [$template, $literal], [], [], [], [])));
        $reverse = new OperationRegistry(new CatalogueModuleFixture(new CompiledRegistry([], [], [], [$literal, $template], [], [], [], [])));

        self::assertSame($forward->fingerprint(), $reverse->fingerprint());
        self::assertSame([$forward->find('v2', 'notes.latest'), []], $forward->match('v2', 'GET', '/notes/latest'));
        self::assertSame([$forward->find('v2', 'notes.get'), ['id' => '42']], $forward->match('v2', 'GET', '/notes/42'));
        foreach ([['v1', 'GET', '/notes/latest'], ['v2', 'POST', '/notes/latest'], ['v2', 'GET', '/notes/'], ['v2', 'GET', '/notes/42/more']] as [$version, $method, $path]) {
            try {
                $forward->match($version, $method, $path);
                self::fail('Unexpected route match.');
            } catch (ApiError $exception) {
                self::assertSame(404, $exception->status);
            }
        }
    }

    public function test_duplicate_ids_across_declaration_sources_never_publish_a_partial_profile(): void
    {
        $api = Api::operation('archive.item.save', 'GET', '/other', ArchiveHandler::class, 'notes.item.read', [], [], version: 'v2')->asQuery();
        $api->declaringModule = 'example/notes';
        $modules = new CatalogueModuleFixture(new CompiledRegistry([], [], [], [$api], [], [], [], []));
        $registry = new OperationRegistry($modules, discoverer: new ModuleDiscoverer(new ModuleInventory(bundled: [new ArchiveModule])));

        try {
            $registry->fingerprint();
            self::fail('Duplicate identifiers must reject the entire catalogue.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('archive.item.save', $exception->getMessage());
        }

        $modules->registry = CompiledRegistry::empty();
        self::assertSame('example/archive', $registry->find('v2', 'archive.item.save')?->module);
    }

    public function test_a_missing_policy_field_never_inherits_a_default_from_another_version(): void
    {
        $data = OperationBinding::read(ArchiveHandler::class)->toArray();
        self::assertIsArray($data['operation']);
        unset($data['operation']['defaultTimeoutMs']);

        $this->expectException(UnexpectedValueException::class);
        OperationBinding::fromArray($data);
    }

    public function test_public_discovery_is_explicit_and_never_relaxes_the_ability(): void
    {
        $binding = OperationBinding::read(PublicArchiveHandler::class);
        $data = $binding->toArray();
        CompiledRegistryStore::assertScalarSafe($data);
        $operation = OperationFactory::fromBinding(OperationBinding::fromArray($data), 'example/archive');
        self::assertSame(OperationAudience::Public, $operation->audience);
        self::assertSame(['archive.v2'], $operation->capabilities);
        self::assertSame('archive.item.read', $operation->ability);

        unset($data['schema']['audience']);
        $this->expectException(UnexpectedValueException::class);
        OperationBinding::fromArray($data);
    }

    public function test_private_operations_require_explicit_exposure_even_for_direct_factory_calls(): void
    {
        $binding = OperationBinding::read(PrivateHandler::class);
        self::assertFalse($binding->exposed());
        $this->expectException(InvalidArgumentException::class);
        OperationFactory::fromBinding($binding, 'example/archive');
    }

    public function test_unsupported_resource_restrictions_cannot_turn_into_an_unrestricted_ability(): void
    {
        $this->expectException(InvalidArgumentException::class);
        OperationBinding::read(RestrictedHandler::class);
    }
}

#[Operation('archive.item.save', true, IdempotencyPolicy::REQUIRED_JCS_7D, defaultTimeoutMs: 750, version: 'v2')]
#[ExposeRest(HttpMethod::POST, '/archive/items', version: 'v2')]
#[RequiresPermission('archive.item.edit')]
#[OperationSchema(inputSchema: ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string']]])]
final readonly class ArchiveHandler implements OperationHandler
{
    public function handle(RequestContext $context, array $input, array $parameters): array
    {
        return [];
    }
}

#[Operation('archive.item.list', version: 'v2')]
#[ExposeRest(HttpMethod::GET, '/archive/items', version: 'v2')]
#[RequiresPermission('archive.item.read')]
#[OperationSchema(audience: OperationAudience::Public, capabilities: ['archive.v2'])]
final readonly class PublicArchiveHandler implements OperationHandler
{
    public function handle(RequestContext $context, array $input, array $parameters): array
    {
        return [];
    }
}

#[Operation('archive.item.refresh')]
final readonly class PrivateHandler {}

#[Operation('archive.item.get', version: 'v2')]
#[ExposeRest(HttpMethod::GET, '/archive/items/{id}', version: 'v2')]
#[RequiresPermission('archive.item.read', resourceParam: 'id')]
#[OperationSchema]
final readonly class RestrictedHandler implements OperationHandler
{
    public function handle(RequestContext $context, array $input, array $parameters): array
    {
        return [];
    }
}

final class ArchiveModule extends ModuleDefinition implements WithOperations
{
    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make('example/archive');
    }

    public function operations(): array
    {
        return [ArchiveHandler::class, PrivateHandler::class];
    }
}
