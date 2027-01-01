<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Operations;

use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Foundation\Invocation\Attributes\OperationSchema;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Foundation\Invocation\Data\OperationBinding;
use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Flex\Operations\Definition\Laravel\OperationFactory;
use Flex\Operations\Idempotency\Enums\IdempotencyRequirement;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;
use InvalidArgumentException;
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
        self::assertSame(IdempotencyRequirement::Required, $operation->idempotency);
        self::assertSame(604_800, $operation->idempotencyRetentionSeconds);
        self::assertSame(750, $operation->defaultTimeoutMs);
        self::assertFalse($operation->mcp);
        self::assertSame(['required', 'string'], $operation->inputRules['name']);

        $context = self::createStub(RequestContext::class);
        $initial = new OperationInvocation($operation, $context, JsonDocuments::capture([]), [], 'key');
        $timed = $initial->withDefaultDeadline(10_000_000);
        self::assertSame(760_000_000, $timed->deadlineMonotonicNs);
        self::assertSame($timed, $timed->withDefaultDeadline(100_000_000));
        self::assertNull($initial->deadlineMonotonicNs);
    }

    public function test_a_missing_policy_field_never_inherits_a_default_from_another_version(): void
    {
        $data = OperationBinding::read(ArchiveHandler::class)->toArray();
        self::assertIsArray($data['operation']);
        unset($data['operation']['defaultTimeoutMs']);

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
