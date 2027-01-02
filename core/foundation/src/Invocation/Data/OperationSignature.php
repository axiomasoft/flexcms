<?php

declare(strict_types=1);

namespace Flex\Foundation\Invocation\Data;

use BackedEnum;
use Flex\Foundation\Invocation\Attributes\Input;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionEnum;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Input contract of an operation whose `handle()` declares typed parameters.
 *
 * Scalars, arrays and backed enums are request input. Every other class is a dependency.
 */
final readonly class OperationSignature
{
    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, class-string<BackedEnum>>  $enums
     * @param  array<string, 'int'|'float'|'bool'>  $scalars
     */
    private function __construct(
        public array $schema,
        public array $enums,
        public array $scalars = [],
    ) {}

    /** @param class-string $handler */
    public static function supports(string $handler): bool
    {
        return ! is_a($handler, OperationHandler::class, true)
            && method_exists($handler, 'handle')
            && new ReflectionMethod($handler, 'handle')->isPublic();
    }

    /** @param class-string $handler */
    public static function of(string $handler): self
    {
        $properties = $required = $enums = $scalars = [];
        foreach (new ReflectionClass($handler)->getMethod('handle')->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (! $type instanceof ReflectionNamedType || $parameter->isVariadic()) {
                throw self::invalid($parameter, 'needs one named type');
            }
            $name = $type->getName();
            if (! $type->isBuiltin() && ! is_a($name, BackedEnum::class, true)) {
                if ($parameter->getAttributes(Input::class) !== []) {
                    throw self::invalid($parameter, 'is a dependency and cannot be request input');
                }

                continue;
            }
            $properties[$parameter->getName()] = self::property($parameter, $type);
            if (! $parameter->isOptional()) {
                $required[] = $parameter->getName();
            }
            if (is_a($name, BackedEnum::class, true)) {
                $enums[$parameter->getName()] = $name;
                $backing = (string) new ReflectionEnum($name)->getBackingType();
                if ($backing === 'int') {
                    $scalars[$parameter->getName()] = 'int';
                }
            } elseif ($name === 'int' || $name === 'float' || $name === 'bool') {
                $scalars[$parameter->getName()] = $name;
            }
        }

        return new self(
            ['type' => 'object'] + ($required === [] ? [] : ['required' => $required])
                + ($properties === [] ? [] : ['properties' => $properties])
                + ['additionalProperties' => false],
            $enums,
            $scalars,
        );
    }

    /** @return array<string, mixed> */
    private static function property(ReflectionParameter $parameter, ReflectionNamedType $type): array
    {
        $input = ($parameter->getAttributes(Input::class)[0] ?? null)?->newInstance() ?? new Input;
        $name = $type->getName();
        $values = $input->in;
        if (is_a($name, BackedEnum::class, true)) {
            $allCases = array_map(static fn (BackedEnum $case): int|string => $case->value, $name::cases());
            if ($input->in !== []) {
                foreach ($input->in as $allowed) {
                    if (! in_array($allowed, $allCases, true)) {
                        throw self::invalid($parameter, 'has #[Input(in: ...)] values outside enum cases');
                    }
                }
                $values = $input->in;
            } else {
                $values = $allCases;
            }
            $name = (string) new ReflectionEnum($name)->getBackingType();
        }
        $json = match ($name) {
            'string' => 'string',
            'int' => 'integer',
            'float' => 'number',
            'bool' => 'boolean',
            'array' => in_array($input->schema['type'] ?? null, ['array', 'object'], true) ? $input->schema['type']
                : throw self::invalid($parameter, 'needs #[Input(schema: [...])] with type array or object'),
            default => throw self::invalid($parameter, "has unsupported type {$name}"),
        };
        [$min, $max] = match ($json) {
            'string' => ['minLength', 'maxLength'],
            'array' => ['minItems', 'maxItems'],
            default => ['minimum', 'maximum'],
        };
        $property = ['type' => $type->allowsNull() ? [$json, 'null'] : $json];
        if ($input->description !== '') {
            $property['description'] = $input->description;
        }
        if ($input->min !== null) {
            $property[$min] = $input->min;
        }
        if ($input->max !== null) {
            $property[$max] = $input->max;
        }
        if ($values !== []) {
            $property['enum'] = $type->allowsNull() ? [...$values, null] : $values;
        }

        return $property + $input->schema;
    }

    private static function invalid(ReflectionParameter $parameter, string $reason): InvalidArgumentException
    {
        $class = $parameter->getDeclaringClass()?->getName() ?? 'operation';

        return new InvalidArgumentException("Parameter \${$parameter->getName()} of {$class}::handle() {$reason}.");
    }
}
