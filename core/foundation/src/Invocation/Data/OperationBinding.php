<?php

declare(strict_types=1);

namespace Flex\Foundation\Invocation\Data;

use Flex\Foundation\Invocation\Attributes\OperationSchema;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Enums\OperationAudience;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\ExposeWire;
use Flex\Sdk\Attributes\HitlPolicy;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\JsonSchemaValueObject;
use InvalidArgumentException;
use Packman\Modules\Data\Extenders\Api;
use ReflectionClass;
use UnexpectedValueException;

/**
 * Reads handler attributes once during discovery. The compiled registry stores
 * scalar data so a warm application can validate it without reflecting handlers.
 */
final readonly class OperationBinding implements JsonSchemaValueObject
{
    /** @param class-string $handler */
    private function __construct(
        public string $handler,
        public Operation $operation,
        private ?ExposeRest $rest,
        private ?RequiresPermission $permission,
        public ?OperationSchema $schema,
        public ?ExposeMcp $mcp,
    ) {
        $operation->assertExposures(rest: $rest, mcp: $mcp);
        if ($rest === null) {
            if ($mcp !== null || $schema !== null || $permission !== null) {
                throw new InvalidArgumentException("Platform operation {$operation->id} requires explicit REST exposure.");
            }

            return;
        }

        // A platform handler has a single ability. Never silently discard a
        // resource restriction, extra guard or middleware during compilation.
        if ($operation->version !== 'v2'
            || $schema === null || $permission === null || $permission->resourceParam !== null
            || $permission->entityType !== null || $rest->middleware !== []) {
            throw new InvalidArgumentException("Unsupported platform operation binding for {$operation->id}.");
        }
        if ($mcp !== null && (! $mcp->useOperationId || $mcp->pinnedDiscovery || trim($schema->mcpCategory) === '')) {
            throw new InvalidArgumentException("The platform MCP catalogue uses the operation id for {$operation->id}.");
        }
    }

    /** @param class-string $handler */
    public static function read(string $handler): self
    {
        $class = new ReflectionClass($handler);
        $operation = self::attribute($class, Operation::class)
            ?? throw new InvalidArgumentException("Missing operation declaration on {$handler}.");
        if ($class->getAttributes(ExposeWire::class) !== [] || $class->getAttributes(RequiresEntitlement::class) !== []) {
            throw new InvalidArgumentException("No platform admission adapter for the requested policies on {$handler}.");
        }

        $rest = self::attribute($class, ExposeRest::class);
        if ($rest !== null && ! $class->implementsInterface(OperationHandler::class)) {
            throw new InvalidArgumentException("Invalid platform operation handler {$handler}.");
        }

        return new self(
            $handler, $operation,
            $rest,
            self::attribute($class, RequiresPermission::class),
            self::attribute($class, OperationSchema::class),
            self::attribute($class, ExposeMcp::class),
        );
    }

    /**
     * @template T of object
     *
     * @param  ReflectionClass<object>  $class
     * @param  class-string<T>  $type
     * @return T|null
     */
    private static function attribute(ReflectionClass $class, string $type): ?object
    {
        $attributes = $class->getAttributes($type);
        if (count($attributes) > 1) {
            throw new InvalidArgumentException("Ambiguous {$type} on {$class->getName()}.");
        }

        return $attributes === [] ? null : $attributes[0]->newInstance();
    }

    public function exposed(): bool
    {
        return $this->rest !== null;
    }

    /** Both the compiled module and the runtime factory apply the same Packman validation. */
    public function declaration(string $module): Api
    {
        if ($this->rest === null || $this->permission === null || $this->schema === null) {
            throw new InvalidArgumentException("Private operation {$this->operation->id} cannot be dispatched by the platform.");
        }
        $policy = $this->operation;
        $schema = $this->schema;
        $api = Api::operation(
            id: $policy->id,
            method: $this->rest->method->value,
            path: $this->rest->path,
            handler: $this->handler,
            ability: $this->permission->permissionKey,
            requestSchema: $schema->inputSchema,
            responseSchema: $schema->outputSchema,
            rules: $schema->inputRules !== [] ? $schema->inputRules : self::deriveInputRules($schema->inputSchema),
            version: $policy->version,
            successStatus: $this->rest->successStatus,
        );
        $api->declaringModule = $module;
        $api->requiredScopes = $schema->requiredScopes;
        $api->capabilities = $schema->capabilities;
        $api->readFields = $schema->readFields;
        $api->writeFields = $schema->writeFields;
        $api->idempotency(match ($policy->idempotency) {
            IdempotencyPolicy::NONE => 'forbidden',
            IdempotencyPolicy::OPTIONAL => 'optional',
            IdempotencyPolicy::REQUIRED_JCS_24H, IdempotencyPolicy::REQUIRED_JCS_7D, IdempotencyPolicy::REQUIRED_JCS_30D => 'required',
        });
        if ($policy->mutation) {
            $api->asCommand();
            $api->effectMode = $schema->effectMode ?? ($policy->transactional ? 'tenant_transactional' : null);
        } else {
            $api->asQuery();
        }

        return $api;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'handler' => $this->handler,
            'operation' => [
                'hitl' => $this->operation->hitl->value,
                'idempotency' => $this->operation->idempotency->value,
            ] + get_object_vars($this->operation),
            'rest' => $this->rest === null ? null : ['method' => $this->rest->method->value] + get_object_vars($this->rest),
            'permission' => $this->permission === null ? null : get_object_vars($this->permission),
            'schema' => $this->schema === null ? null : ['audience' => $this->schema->audience->value] + get_object_vars($this->schema),
            'mcp' => $this->mcp === null ? null : get_object_vars($this->mcp),
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        $handler = $data['handler'] ?? null;
        $operation = $data['operation'] ?? null;
        $rest = $data['rest'] ?? null;
        $schema = $data['schema'] ?? null;
        // OperationFactory validates the handler before exposing it. Reading
        // another facet such as panel metadata must not autoload every handler.
        if (! is_string($handler) || trim($handler) === '' || ! is_array($operation)
            || ! is_string($operation['hitl'] ?? null) || ! is_string($operation['idempotency'] ?? null)
            || ($schema !== null && (! is_array($schema) || ! is_string($schema['audience'] ?? null)))
            || ($rest !== null && (! is_array($rest) || ! is_string($rest['method'] ?? null)))) {
            throw new UnexpectedValueException('Invalid operation metadata. Rebuild the module registry.');
        }

        $operation['hitl'] = HitlPolicy::from($operation['hitl']);
        $operation['idempotency'] = IdempotencyPolicy::from($operation['idempotency']);
        if ($rest !== null) {
            $rest['method'] = HttpMethod::from($rest['method']);
        }
        if ($schema !== null) {
            $schema['audience'] = OperationAudience::from($schema['audience']);
        }
        /** @var class-string $handler */
        $result = new self(
            $handler,
            new Operation(...$operation),
            $rest !== null ? new ExposeRest(...$rest) : null,
            is_array($data['permission'] ?? null) ? new RequiresPermission(...$data['permission']) : null,
            $schema !== null ? new OperationSchema(...$schema) : null,
            is_array($data['mcp'] ?? null) ? new ExposeMcp(...$data['mcp']) : null,
        );
        // Missing policy fields must never quietly acquire constructor defaults.
        if ($result->toArray() !== $data) {
            throw new UnexpectedValueException('Incomplete operation metadata. Rebuild the module registry.');
        }

        return $result;
    }

    /**
     * Derives strict Laravel validation rules from a JSON Schema object when an operation
     * declares `inputSchema` without explicit `inputRules`.
     *
     * @param  array<array-key, mixed>  $schema
     * @return array<string, list<string>>
     */
    private static function deriveInputRules(array $schema): array
    {
        $properties = $schema['properties'] ?? null;
        if (! is_array($properties) || $properties === []) {
            return [];
        }

        $requiredList = is_array($schema['required'] ?? null)
            ? array_values(array_filter($schema['required'], 'is_string'))
            : [];

        $rules = [];
        foreach ($properties as $name => $definition) {
            if (! is_string($name) || ! is_array($definition)) {
                continue;
            }

            $fieldRules = [in_array($name, $requiredList, true) ? 'required' : 'sometimes'];
            $rawType = $definition['type'] ?? null;
            $types = is_array($rawType)
                ? array_values(array_filter($rawType, 'is_string'))
                : (is_string($rawType) ? [$rawType] : []);

            if (in_array('null', $types, true)) {
                $fieldRules[] = 'nullable';
            }

            $nonNull = array_values(array_filter($types, static fn (string $t): bool => $t !== 'null'));
            if (count($nonNull) === 1) {
                $mapped = match ($nonNull[0]) {
                    'string' => 'string',
                    'integer' => 'integer',
                    'number' => 'numeric',
                    'boolean' => 'boolean',
                    'array', 'object' => 'array',
                    default => null,
                };
                if ($mapped !== null) {
                    $fieldRules[] = $mapped;
                }
            }

            $rules[$name] = $fieldRules;
        }

        return $rules;
    }
}
