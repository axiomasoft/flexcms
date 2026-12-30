<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Operations;

use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\ExposeWire;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use InvalidArgumentException;

/**
 * Compiled, immutable description of one operation as produced by the build-time manifest compiler.
 *
 * Scenario classes follow `CF-05`: mutations end with `Action`, reads end with `Query`;
 * `*Operation`, `*CommandHandler` and `*QueryHandler` are rejected.
 */
final readonly class OperationDescriptor
{
    private const string CLASS_NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D';

    private const string HANDLER_SHORT_NAME_PATTERN = '/^[A-Z][A-Za-z0-9]+(Action|Query)$/D';

    private const string CONTRACT_HASH_PATTERN = '/^([a-z0-9-]+:)?[0-9a-f]{64}$/D';

    /**
     * @param  list<RequiresEntitlement>  $entitlements
     * @param  list<RequiresPermission>  $permissions
     * @param  array<string, mixed>  $inputSchema
     * @param  array<string, mixed>  $outputSchema
     *
     * @throws InvalidArgumentException when the descriptor violates the operation contract
     */
    public function __construct(
        public Operation $operation,
        public string $handlerClass,
        public string $inputClass,
        public string $outputClass,
        public ?ExposeRest $rest,
        public ?ExposeWire $wire,
        public ?ExposeMcp $mcp,
        public array $entitlements,
        public array $permissions,
        public array $inputSchema,
        public array $outputSchema,
        public string $contractHash,
    ) {
        self::assertClassName($handlerClass, 'handlerClass');
        self::assertClassName($inputClass, 'inputClass');
        self::assertClassName($outputClass, 'outputClass');

        $handlerShortName = self::shortName($handlerClass);
        if (preg_match(self::HANDLER_SHORT_NAME_PATTERN, $handlerShortName) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'OperationDescriptor handlerClass "%s" must end with "Action" or "Query" (no *Operation, *CommandHandler, *QueryHandler).',
                $handlerClass,
            ));
        }

        if ($operation->mutation && str_ends_with($handlerShortName, 'Query')) {
            throw new InvalidArgumentException(sprintf(
                'OperationDescriptor "%s": mutation operations must be implemented by an *Action class.',
                $operation->id,
            ));
        }

        if (! $operation->mutation && str_ends_with($handlerShortName, 'Action')) {
            throw new InvalidArgumentException(sprintf(
                'OperationDescriptor "%s": read operations must be implemented by a *Query class.',
                $operation->id,
            ));
        }

        if ($operation->mutation && $rest !== null && $rest->method->isSafe()) {
            throw new InvalidArgumentException(sprintf(
                'OperationDescriptor "%s": mutation operations must not be exposed over a safe REST verb.',
                $operation->id,
            ));
        }

        if ($operation->mutation && $wire !== null && $wire->method->isSafe()) {
            throw new InvalidArgumentException(sprintf(
                'OperationDescriptor "%s": mutation operations must not be exposed over a safe Wire verb.',
                $operation->id,
            ));
        }

        if ($mcp !== null && $operation->mutation && $mcp->readOnlyHint) {
            throw new InvalidArgumentException(sprintf(
                'OperationDescriptor "%s": mutation operations must not advertise readOnlyHint.',
                $operation->id,
            ));
        }

        if ($mcp !== null && ! $operation->mutation && $mcp->destructiveHint) {
            throw new InvalidArgumentException(sprintf(
                'OperationDescriptor "%s": read operations must not advertise destructiveHint.',
                $operation->id,
            ));
        }

        self::assertListOf($entitlements, RequiresEntitlement::class, 'entitlements');
        self::assertListOf($permissions, RequiresPermission::class, 'permissions');
        self::assertStringKeyed($inputSchema, 'inputSchema');
        self::assertStringKeyed($outputSchema, 'outputSchema');

        if (preg_match(self::CONTRACT_HASH_PATTERN, $contractHash) !== 1) {
            throw new InvalidArgumentException(
                'OperationDescriptor contractHash must be a lowercase hex SHA-256 digest with an optional "<scheme>:" prefix.',
            );
        }
    }

    #[\NoDiscard]
    public function id(): string
    {
        return $this->operation->id;
    }

    private static function assertClassName(string $className, string $field): void
    {
        if (preg_match(self::CLASS_NAME_PATTERN, ltrim($className, '\\')) !== 1) {
            throw new InvalidArgumentException(sprintf('OperationDescriptor %s must be a fully qualified class name.', $field));
        }
    }

    private static function shortName(string $className): string
    {
        $position = strrpos($className, '\\');

        return $position === false ? $className : substr($className, $position + 1);
    }

    /**
     * @param  array<mixed>  $values
     * @param  class-string  $expectedClass
     */
    private static function assertListOf(array $values, string $expectedClass, string $field): void
    {
        if (! array_is_list($values)) {
            throw new InvalidArgumentException(sprintf('OperationDescriptor %s must be a list.', $field));
        }

        foreach ($values as $value) {
            if (! $value instanceof $expectedClass) {
                throw new InvalidArgumentException(sprintf(
                    'OperationDescriptor %s must contain only %s instances.',
                    $field,
                    $expectedClass,
                ));
            }
        }
    }

    /**
     * @param  array<mixed>  $schema
     */
    private static function assertStringKeyed(array $schema, string $field): void
    {
        foreach (array_keys($schema) as $key) {
            if (! is_string($key)) {
                throw new InvalidArgumentException(sprintf('OperationDescriptor %s must be a string-keyed JSON Schema object.', $field));
            }
        }
    }
}
