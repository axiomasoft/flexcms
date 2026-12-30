<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Operations;

use BackedEnum;
use InvalidArgumentException;
use PhpToken;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use Stringable;
use UnitEnum;
use WeakMap;

/**
 * Build-time DTO to JSON Schema Draft 2020-12 compiler with mandatory recursive
 * boundary validation (S11, S17).
 */
final readonly class SchemaCompiler
{
    public const string DRAFT_2020_12_URI = 'https://json-schema.org/draft/2020-12/schema';

    public function __construct(
        private RecursiveBoundarySchemaValidator $boundaryValidator = new RecursiveBoundarySchemaValidator,
    ) {}

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function compileDtoClass(
        string $dtoClass,
        BoundarySchemaPolicy $policy,
        bool $isInput = true,
    ): array {
        if (! class_exists($dtoClass)) {
            throw new InvalidArgumentException(sprintf('DTO class "%s" does not exist.', $dtoClass));
        }

        /** @var ReflectionClass<object> $rootRef */
        $rootRef = new ReflectionClass($dtoClass);
        $this->assertValidDtoReflection($rootRef);

        /** @var array<string, array<string, mixed>> $defs */
        $defs = [];
        /** @var array<string, string> $classToDefKey */
        $classToDefKey = [];

        $rootSchema = $this->buildObjectSchema($rootRef, $policy, $isInput, $defs, $classToDefKey);

        $schema = [
            '$schema' => self::DRAFT_2020_12_URI,
            ...$rootSchema,
        ];

        if ($defs !== []) {
            ksort($defs, SORT_STRING);
            $schema['$defs'] = $defs;
        }

        $this->boundaryValidator->validate($schema, $policy, $isInput, '#');

        return $schema;
    }

    /**
     * @param  ReflectionClass<object>  $classRef
     */
    private function assertValidDtoReflection(ReflectionClass $classRef): void
    {
        if ($classRef->isInterface() || $classRef->isAbstract() || $classRef->isEnum() || ! $classRef->isReadOnly()) {
            throw new InvalidArgumentException(sprintf(
                'DTO class "%s" must be a concrete readonly class.',
                $classRef->getName(),
            ));
        }
    }

    /**
     * @param  ReflectionClass<object>  $classRef
     * @param  array<string, array<string, mixed>>  $defs
     * @param  array<string, string>  $classToDefKey
     * @return array<string, mixed>
     */
    private function buildObjectSchema(
        ReflectionClass $classRef,
        BoundarySchemaPolicy $policy,
        bool $isInput,
        array &$defs,
        array &$classToDefKey,
    ): array {
        $constructor = $classRef->getConstructor();
        $ctorDocRaw = $constructor instanceof ReflectionMethod ? $constructor->getDocComment() : false;
        $ctorDoc = $ctorDocRaw !== false ? $ctorDocRaw : '';

        /** @var array<string, array<string, mixed>> $properties */
        $properties = [];
        /** @var list<string> $required */
        $required = [];

        if ($constructor !== null) {
            if (! $constructor->isPublic()) {
                throw new InvalidArgumentException(sprintf(
                    'DTO class "%s" must declare a public constructor.',
                    $classRef->getName(),
                ));
            }

            $constructorClass = $constructor->getDeclaringClass();
            foreach ($constructor->getParameters() as $param) {
                $paramName = $param->getName();
                $propRef = $classRef->hasProperty($paramName) ? $classRef->getProperty($paramName) : null;
                $propDocRaw = $propRef instanceof ReflectionProperty ? $propRef->getDocComment() : false;
                $propDoc = $propDocRaw !== false ? $propDocRaw : '';

                $hasNonMonetaryMarker = $this->detectNonMonetaryMarker(
                    $param,
                    $propRef,
                    $ctorDoc,
                    $propDoc,
                    $policy->nonMonetaryNumberMarker,
                );

                $propertyType = $this->extractPropertyDocType($propDoc);
                $docTypeExpr = $propertyType ?? $this->extractParameterDocType($paramName, $ctorDoc);
                $declaringClass = $propertyType !== null && $propRef !== null
                    ? $propRef->getDeclaringClass()
                    : $constructorClass;

                $properties[$paramName] = $this->compileParameterType(
                    $param->getType(),
                    $docTypeExpr,
                    $declaringClass,
                    $policy,
                    $isInput,
                    $hasNonMonetaryMarker,
                    $paramName,
                    $defs,
                    $classToDefKey,
                );

                if (! $param->isDefaultValueAvailable() && ! $param->allowsNull()) {
                    $required[] = $paramName;
                }
            }
        }

        $objectSchema = [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => $properties,
        ];

        if ($required !== []) {
            $objectSchema['required'] = $required;
        }

        return $objectSchema;
    }

    /**
     * @param  ReflectionClass<object>  $declaringClass
     * @param  array<string, array<string, mixed>>  $defs
     * @param  array<string, string>  $classToDefKey
     * @return array<string, mixed>
     */
    private function compileParameterType(
        ?ReflectionType $reflectionType,
        ?string $docTypeExpr,
        ReflectionClass $declaringClass,
        BoundarySchemaPolicy $policy,
        bool $isInput,
        bool $hasNonMonetaryMarker,
        string $paramName,
        array &$defs,
        array &$classToDefKey,
    ): array {
        if ($reflectionType === null) {
            throw new InvalidArgumentException(sprintf(
                'Parameter "$%s" of DTO "%s" must have an explicit type declaration.',
                $paramName,
                $declaringClass->getName(),
            ));
        }

        if ($reflectionType instanceof ReflectionNamedType) {
            $base = $this->compileNamedReflectionType(
                $reflectionType,
                $docTypeExpr,
                $declaringClass,
                $policy,
                $isInput,
                $hasNonMonetaryMarker,
                $paramName,
                $defs,
                $classToDefKey,
            );

            return $reflectionType->allowsNull() ? $this->makeNullable($base) : $base;
        }

        if ($reflectionType instanceof ReflectionUnionType) {
            $nonNullMembers = [];
            $nullable = false;

            foreach ($reflectionType->getTypes() as $memberType) {
                if (! $memberType instanceof ReflectionNamedType) {
                    throw new InvalidArgumentException(sprintf(
                        'Parameter "$%s" of DTO "%s" uses an unsupported intersection member in union type.',
                        $paramName,
                        $declaringClass->getName(),
                    ));
                }

                if ($memberType->getName() === 'null') {
                    $nullable = true;

                    continue;
                }

                $nonNullMembers[] = $this->compileNamedReflectionType(
                    $memberType,
                    $docTypeExpr,
                    $declaringClass,
                    $policy,
                    $isInput,
                    $hasNonMonetaryMarker,
                    $paramName,
                    $defs,
                    $classToDefKey,
                );
            }

            if (count($nonNullMembers) === 1) {
                return $nullable ? $this->makeNullable($nonNullMembers[0]) : $nonNullMembers[0];
            }

            if ($nullable) {
                $nonNullMembers[] = ['type' => 'null'];
            }

            return ['anyOf' => $nonNullMembers];
        }

        throw new InvalidArgumentException(sprintf(
            'Parameter "$%s" of DTO "%s" uses an unsupported intersection type.',
            $paramName,
            $declaringClass->getName(),
        ));
    }

    /**
     * @param  ReflectionClass<object>  $declaringClass
     * @param  array<string, array<string, mixed>>  $defs
     * @param  array<string, string>  $classToDefKey
     * @return array<string, mixed>
     */
    private function compileNamedReflectionType(
        ReflectionNamedType $namedType,
        ?string $docTypeExpr,
        ReflectionClass $declaringClass,
        BoundarySchemaPolicy $policy,
        bool $isInput,
        bool $hasNonMonetaryMarker,
        string $paramName,
        array &$defs,
        array &$classToDefKey,
    ): array {
        $typeName = $namedType->getName();

        if ($namedType->isBuiltin()) {
            return match ($typeName) {
                'string' => ['type' => 'string'],
                'int' => ['type' => 'integer'],
                'bool' => ['type' => 'boolean'],
                'float' => $hasNonMonetaryMarker
                    ? ['type' => 'number', $policy->nonMonetaryNumberMarker => true]
                    : ['type' => 'number'],
                'array' => $this->compileArrayFromDocType(
                    $docTypeExpr,
                    $declaringClass,
                    $policy,
                    $isInput,
                    $hasNonMonetaryMarker,
                    $paramName,
                    $defs,
                    $classToDefKey,
                ),
                default => throw new InvalidArgumentException(sprintf(
                    'Unsupported builtin type "%s" on parameter "$%s" of DTO "%s".',
                    $typeName,
                    $paramName,
                    $declaringClass->getName(),
                )),
            };
        }

        return $this->compileClassType(
            $typeName,
            $policy,
            $isInput,
            $defs,
            $classToDefKey,
        );
    }

    /**
     * @param  array<string, array<string, mixed>>  $defs
     * @param  array<string, string>  $classToDefKey
     * @return array<string, mixed>
     */
    private function compileClassType(
        string $className,
        BoundarySchemaPolicy $policy,
        bool $isInput,
        array &$defs,
        array &$classToDefKey,
    ): array {
        if (enum_exists($className)) {
            if (! is_subclass_of($className, BackedEnum::class)) {
                throw new InvalidArgumentException(sprintf(
                    'Enum "%s" must be a BackedEnum to be compiled into JSON Schema.',
                    $className,
                ));
            }

            $cases = $className::cases();
            if ($cases === []) {
                throw new InvalidArgumentException(sprintf('BackedEnum "%s" has zero cases.', $className));
            }

            $values = array_map(
                static fn (BackedEnum $case): int|string => $case->value,
                $cases,
            );
            $jsonType = is_int($values[0]) ? 'integer' : 'string';

            return [
                'type' => $jsonType,
                'enum' => $values,
            ];
        }

        if (! class_exists($className)) {
            throw new InvalidArgumentException(sprintf(
                'Referenced class "%s" does not exist or is an interface.',
                $className,
            ));
        }

        /** @var ReflectionClass<object> $targetRef */
        $targetRef = new ReflectionClass($className);
        if ($targetRef->isSubclassOf(UnitEnum::class)) {
            throw new InvalidArgumentException(sprintf('UnitEnum "%s" is not backed.', $className));
        }

        if ($this->isSingleStringValueObject($targetRef)) {
            return ['type' => 'string'];
        }

        $this->assertValidDtoReflection($targetRef);

        $fqcn = $targetRef->getName();
        if (isset($classToDefKey[$fqcn])) {
            return ['$ref' => '#/$defs/'.$classToDefKey[$fqcn]];
        }

        $defKey = $this->allocateDefKey($fqcn, $targetRef->getShortName(), $defs);

        $classToDefKey[$fqcn] = $defKey;
        // Reserve slot before recursion to prevent infinite loops on self-referencing DTOs
        $defs[$defKey] = ['type' => 'object', 'additionalProperties' => false, 'properties' => []];
        $defs[$defKey] = $this->buildObjectSchema($targetRef, $policy, $isInput, $defs, $classToDefKey);

        return ['$ref' => '#/$defs/'.$defKey];
    }

    /**
     * @param  array<string, array<string, mixed>>  $defs
     */
    private function allocateDefKey(string $fqcn, string $shortName, array $defs): string
    {
        if (! isset($defs[$shortName])) {
            return $shortName;
        }

        $candidateBase = str_replace('\\', '_', $fqcn);
        if (! isset($defs[$candidateBase])) {
            return $candidateBase;
        }

        $suffix = 2;
        while (isset($defs[$candidateBase.'_'.$suffix])) {
            $suffix++;
        }

        return $candidateBase.'_'.$suffix;
    }

    /**
     * @param  ReflectionClass<object>  $classRef
     */
    private function isSingleStringValueObject(ReflectionClass $classRef): bool
    {
        $publicProps = array_values(array_filter(
            $classRef->getProperties(ReflectionProperty::IS_PUBLIC),
            static fn (ReflectionProperty $prop): bool => ! $prop->isStatic(),
        ));

        if (count($publicProps) !== 1) {
            return false;
        }

        $onlyProp = $publicProps[0];
        $propType = $onlyProp->getType();
        if (! $propType instanceof ReflectionNamedType || ! $propType->isBuiltin() || $propType->getName() !== 'string') {
            return false;
        }

        if ($onlyProp->getName() === 'value') {
            return true;
        }

        if ($classRef->implementsInterface(Stringable::class)) {
            return true;
        }

        $ctor = $classRef->getConstructor();

        return $ctor !== null && ! $ctor->isPublic();
    }

    /**
     * @param  ReflectionClass<object>  $declaringClass
     * @param  array<string, array<string, mixed>>  $defs
     * @param  array<string, string>  $classToDefKey
     * @return array<string, mixed>
     */
    private function compileArrayFromDocType(
        ?string $docTypeExpr,
        ReflectionClass $declaringClass,
        BoundarySchemaPolicy $policy,
        bool $isInput,
        bool $hasNonMonetaryMarker,
        string $paramName,
        array &$defs,
        array &$classToDefKey,
    ): array {
        if ($docTypeExpr === null || trim($docTypeExpr) === '') {
            throw new InvalidArgumentException(sprintf(
                'Parameter "$%s" of DTO "%s" uses array without PHPDoc generic type (expected list<T>).',
                $paramName,
                $declaringClass->getName(),
            ));
        }

        // Strip "|null" or "null|" from outer docType if parameter is nullable
        $parts = $this->splitTopLevel($docTypeExpr, '|');
        $nonNullParts = array_values(array_filter(
            $parts,
            static fn (string $part): bool => strtolower($part) !== 'null',
        ));

        if (count($nonNullParts) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Parameter "$%s" of DTO "%s" has ambiguous array PHPDoc "%s".',
                $paramName,
                $declaringClass->getName(),
                $docTypeExpr,
            ));
        }

        return $this->compileDocTypeExpression(
            $nonNullParts[0],
            $declaringClass,
            $policy,
            $isInput,
            $hasNonMonetaryMarker,
            $paramName,
            $defs,
            $classToDefKey,
        );
    }

    /**
     * @param  ReflectionClass<object>  $declaringClass
     * @param  array<string, array<string, mixed>>  $defs
     * @param  array<string, string>  $classToDefKey
     * @return array<string, mixed>
     */
    private function compileDocTypeExpression(
        string $expr,
        ReflectionClass $declaringClass,
        BoundarySchemaPolicy $policy,
        bool $isInput,
        bool $hasNonMonetaryMarker,
        string $paramName,
        array &$defs,
        array &$classToDefKey,
    ): array {
        $trimmed = trim($expr);
        if (str_starts_with($trimmed, '?')) {
            $inner = $this->compileDocTypeExpression(
                substr($trimmed, 1),
                $declaringClass,
                $policy,
                $isInput,
                $hasNonMonetaryMarker,
                $paramName,
                $defs,
                $classToDefKey,
            );

            return $this->makeNullable($inner);
        }

        $unionParts = $this->splitTopLevel($trimmed, '|');
        if (count($unionParts) > 1) {
            $nullable = false;
            $compiledMembers = [];
            foreach ($unionParts as $part) {
                if (strtolower($part) === 'null') {
                    $nullable = true;

                    continue;
                }
                $compiledMembers[] = $this->compileDocTypeExpression(
                    $part,
                    $declaringClass,
                    $policy,
                    $isInput,
                    $hasNonMonetaryMarker,
                    $paramName,
                    $defs,
                    $classToDefKey,
                );
            }

            if (count($compiledMembers) === 1) {
                return $nullable ? $this->makeNullable($compiledMembers[0]) : $compiledMembers[0];
            }

            if ($nullable) {
                $compiledMembers[] = ['type' => 'null'];
            }

            return ['anyOf' => $compiledMembers];
        }

        if (preg_match('/^(list|non-empty-list)\s*<\s*(.+)\s*>$/s', $trimmed, $m) === 1) {
            $itemSchema = $this->compileDocTypeExpression(
                $m[2],
                $declaringClass,
                $policy,
                $isInput,
                $hasNonMonetaryMarker,
                $paramName,
                $defs,
                $classToDefKey,
            );

            $result = [
                'type' => 'array',
                'items' => $itemSchema,
            ];
            if ($m[1] === 'non-empty-list') {
                $result['minItems'] = 1;
            }

            return $result;
        }

        if (str_ends_with($trimmed, '[]')) {
            $itemSchema = $this->compileDocTypeExpression(
                substr($trimmed, 0, -2),
                $declaringClass,
                $policy,
                $isInput,
                $hasNonMonetaryMarker,
                $paramName,
                $defs,
                $classToDefKey,
            );

            return [
                'type' => 'array',
                'items' => $itemSchema,
            ];
        }

        if (preg_match('/^array\s*<\s*([^,<>]+)\s*,\s*(.+)\s*>$/s', $trimmed, $m) === 1) {
            $keyType = strtolower(trim($m[1]));
            $valSchema = $this->compileDocTypeExpression(
                $m[2],
                $declaringClass,
                $policy,
                $isInput,
                $hasNonMonetaryMarker,
                $paramName,
                $defs,
                $classToDefKey,
            );

            if ($keyType === 'int' || $keyType === 'integer') {
                return [
                    'type' => 'array',
                    'items' => $valSchema,
                ];
            }

            if ($keyType === 'string' || $keyType === 'array-key' || $keyType === 'int|string' || $keyType === 'string|int') {
                return [
                    'type' => 'object',
                    'additionalProperties' => $valSchema,
                ];
            }
        }

        if (preg_match('/^array\s*\{(.*)\}$/s', $trimmed, $m) === 1) {
            return $this->compileArrayShape(
                $m[1],
                $declaringClass,
                $policy,
                $isInput,
                $hasNonMonetaryMarker,
                $paramName,
                $defs,
                $classToDefKey,
            );
        }

        $lower = strtolower($trimmed);

        return match ($lower) {
            'string', 'non-empty-string' => ['type' => 'string'],
            'int', 'integer', 'positive-int', 'non-negative-int' => ['type' => 'integer'],
            'bool', 'boolean' => ['type' => 'boolean'],
            'float', 'double' => $hasNonMonetaryMarker
                ? ['type' => 'number', $policy->nonMonetaryNumberMarker => true]
                : ['type' => 'number'],
            'array-key' => ['type' => ['string', 'integer']],
            'mixed' => ['type' => ['string', 'integer', 'boolean', 'object', 'array', 'null']],
            default => $this->compileClassType(
                $this->resolveTypeName($trimmed, $declaringClass),
                $policy,
                $isInput,
                $defs,
                $classToDefKey,
            ),
        };
    }

    /**
     * @param  ReflectionClass<object>  $declaringClass
     * @param  array<string, array<string, mixed>>  $defs
     * @param  array<string, string>  $classToDefKey
     * @return array<string, mixed>
     */
    private function compileArrayShape(
        string $body,
        ReflectionClass $declaringClass,
        BoundarySchemaPolicy $policy,
        bool $isInput,
        bool $hasNonMonetaryMarker,
        string $paramName,
        array &$defs,
        array &$classToDefKey,
    ): array {
        $properties = [];
        $required = [];
        foreach ($this->splitTopLevel($body, ',') as $entry) {
            if ($entry === '') {
                continue;
            }
            if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)(\?)?\s*:\s*(.+)$/s', $entry, $em) !== 1) {
                throw new InvalidArgumentException(sprintf(
                    'Unsupported array shape entry "%s" on parameter "$%s" of DTO "%s".',
                    $entry,
                    $paramName,
                    $declaringClass->getName(),
                ));
            }
            $propName = $em[1];
            $optional = $em[2] === '?';
            $propSchema = $this->compileDocTypeExpression(
                $em[3],
                $declaringClass,
                $policy,
                $isInput,
                $hasNonMonetaryMarker,
                $paramName.'.'.$propName,
                $defs,
                $classToDefKey,
            );
            $properties[$propName] = $propSchema;
            if (! $optional && ! $this->isSchemaNullable($propSchema)) {
                $required[] = $propName;
            }
        }

        $schema = [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => $properties,
        ];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /**
     * @return list<string>
     */
    private function splitTopLevel(string $expression, string $separator): array
    {
        $parts = [];
        $depth = 0;
        $start = 0;
        $length = strlen($expression);

        for ($i = 0; $i < $length; $i++) {
            $ch = $expression[$i];
            if ($ch === '<' || $ch === '(' || $ch === '{' || $ch === '[') {
                $depth++;
            } elseif ($ch === '>' || $ch === ')' || $ch === '}' || $ch === ']') {
                $depth--;
            } elseif ($ch === $separator && $depth === 0) {
                $parts[] = trim(substr($expression, $start, $i - $start));
                $start = $i + 1;
            }
        }

        $last = trim(substr($expression, $start));
        if ($last !== '') {
            $parts[] = $last;
        }

        return $parts;
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function isSchemaNullable(array $schema): bool
    {
        $type = $schema['type'] ?? null;
        if ($type === 'null' || (is_array($type) && in_array('null', $type, true))) {
            return true;
        }

        if (isset($schema['anyOf']) && is_array($schema['anyOf'])) {
            foreach ($schema['anyOf'] as $member) {
                if (is_array($member) && ($member['type'] ?? null) === 'null') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function makeNullable(array $schema): array
    {
        if (isset($schema['type']) && is_string($schema['type']) && ! isset($schema['enum'])) {
            $schema['type'] = [$schema['type'], 'null'];

            return $schema;
        }

        return [
            'anyOf' => [
                $schema,
                ['type' => 'null'],
            ],
        ];
    }

    private function extractPropertyDocType(string $propDoc): ?string
    {
        if ($propDoc !== '' && preg_match('/@var\s+([^\r\n*]+)/', $propDoc, $varMatch) === 1) {
            $candidate = $this->extractLeadingTypeExpression(trim($varMatch[1]));
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }

    private function extractParameterDocType(string $paramName, string $ctorDoc): ?string
    {
        if ($ctorDoc !== '') {
            $collecting = false;
            $buffer = '';
            $targetVar = '$'.$paramName;

            $lines = preg_split('/\R/', $ctorDoc);
            foreach ($lines !== false ? $lines : [] as $rawLine) {
                $clean = preg_replace('/^\s*(?:\/\*\*|\*\/|\*) ?/', '', $rawLine) ?? '';
                $trimmedLine = trim($clean);
                if (str_ends_with($trimmedLine, '*/')) {
                    $trimmedLine = trim(substr($trimmedLine, 0, -2));
                }

                if (str_starts_with($trimmedLine, '@')) {
                    $collecting = false;
                    $buffer = '';
                    if (preg_match('/^@param\s+(.+)$/', $trimmedLine, $m) === 1) {
                        $collecting = true;
                        $buffer = $m[1];
                    }
                } elseif ($collecting) {
                    $buffer .= ' '.$trimmedLine;
                }

                if ($collecting && preg_match('/^(.+?)\s+(\$[A-Za-z_][A-Za-z0-9_]*)(?:\s|$)/s', $buffer, $pm) === 1) {
                    if ($pm[2] === $targetVar) {
                        return trim($pm[1]);
                    }
                    $collecting = false;
                    $buffer = '';
                }
            }
        }

        return null;
    }

    private function extractLeadingTypeExpression(string $rest): string
    {
        $depth = 0;
        $len = strlen($rest);
        $out = '';

        for ($i = 0; $i < $len; $i++) {
            $ch = $rest[$i];
            if ($ch === '<' || $ch === '(' || $ch === '{' || $ch === '[') {
                $depth++;
                $out .= $ch;

                continue;
            }
            if ($ch === '>' || $ch === ')' || $ch === '}' || $ch === ']') {
                $depth--;
                $out .= $ch;

                continue;
            }
            if (($ch === ' ' || $ch === "\t") && $depth === 0) {
                $remaining = ltrim(substr($rest, $i));
                if (str_starts_with($remaining, '|')) {
                    continue;
                }
                if (str_ends_with(rtrim($out), '|')) {
                    continue;
                }

                break;
            }
            $out .= $ch;
        }

        return trim($out);
    }

    private function detectNonMonetaryMarker(
        ReflectionParameter $param,
        ?ReflectionProperty $prop,
        string $ctorDoc,
        string $propDoc,
        string $markerName,
    ): bool {
        if ($propDoc !== '' && $this->docTextIndicatesNonMonetary($propDoc, $markerName)) {
            return true;
        }

        if ($ctorDoc !== '') {
            $paramName = $param->getName();
            $lines = preg_split('/\R/', $ctorDoc);
            foreach ($lines !== false ? $lines : [] as $line) {
                if (preg_match('/\$'.preg_quote($paramName, '/').'\b/', $line) === 1
                    && $this->docTextIndicatesNonMonetary($line, $markerName)) {
                    return true;
                }
            }
        }

        $attributes = $param->getAttributes();
        if ($prop !== null) {
            $attributes = [...$attributes, ...$prop->getAttributes()];
        }

        foreach ($attributes as $attr) {
            if ($this->attributeIndicatesNonMonetary($attr, $markerName)) {
                return true;
            }
        }

        return false;
    }

    private function docTextIndicatesNonMonetary(string $docText, string $markerName): bool
    {
        $quotedMarker = preg_quote($markerName, '/');

        if (preg_match('/(?<![A-Za-z0-9_-])'.$quotedMarker.'\s*(?::|=)\s*(?:"true"|\'true\'|true)\b/i', $docText) === 1) {
            return true;
        }

        return preg_match(
            '/(?:^|\s)@'.$quotedMarker.'(?![A-Za-z0-9_-])(?!\s*(?::|=)?\s*(?:false|0|no)\b)/im',
            $docText,
        ) === 1;
    }

    /**
     * @param  ReflectionAttribute<object>  $attr
     */
    private function attributeIndicatesNonMonetary(ReflectionAttribute $attr, string $markerName): bool
    {
        $attrName = $attr->getName();
        $shortPos = strrpos($attrName, '\\');
        $shortName = $shortPos === false ? $attrName : substr($attrName, $shortPos + 1);
        $args = $attr->getArguments();

        if (in_array(strtolower($shortName), ['nonmonetary', 'nonmonetarynumber'], true)) {
            $explicitVal = $args[$markerName] ?? $args['nonMonetary'] ?? $args['enabled'] ?? $args['value'] ?? $args[0] ?? true;

            return $explicitVal === true;
        }

        if (($args[$markerName] ?? null) === true || ($args['nonMonetary'] ?? null) === true) {
            return true;
        }

        foreach ($args as $argValue) {
            if (is_array($argValue) && ($argValue[$markerName] ?? null) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  ReflectionClass<object>  $declaringClass
     */
    private function resolveTypeName(string $rawType, ReflectionClass $declaringClass): string
    {
        $clean = trim($rawType);
        if ($clean === 'self' || $clean === 'static') {
            return $declaringClass->getName();
        }

        if (str_starts_with($clean, '\\')) {
            return ltrim($clean, '\\');
        }

        $firstSlash = strpos($clean, '\\');
        $head = strtolower($firstSlash === false ? $clean : substr($clean, 0, $firstSlash));
        $tail = $firstSlash === false ? '' : substr($clean, $firstSlash);

        if ($head === 'namespace' && $firstSlash !== false) {
            return ltrim($declaringClass->getNamespaceName().$tail, '\\');
        }

        /** @var WeakMap<ReflectionClass<object>, array<string, string>> $importsByClass */
        static $importsByClass = new WeakMap;
        $imports = $importsByClass[$declaringClass] ??= $this->resolveFileImports($declaringClass);
        if (isset($imports[$head])) {
            return $imports[$head].$tail;
        }

        $ns = $declaringClass->getNamespaceName();
        if ($ns !== '') {
            $nsCandidate = $ns.'\\'.$clean;
            if (class_exists($nsCandidate) || enum_exists($nsCandidate)) {
                return $nsCandidate;
            }
        }

        return $clean;
    }

    /**
     * @param  ReflectionClass<object>  $classRef
     * @return array<string, string>
     */
    private function resolveFileImports(ReflectionClass $classRef): array
    {
        $fileName = $classRef->getFileName();
        $startLine = $classRef->getStartLine();
        if ($fileName === false || $startLine === false || ! is_file($fileName)) {
            return [];
        }

        $source = file_get_contents($fileName);
        if (! is_string($source)) {
            return [];
        }

        $tokens = array_values(array_filter(
            PhpToken::tokenize($source),
            static fn (PhpToken $token): bool => ! $token->isIgnorable(),
        ));
        $imports = [];
        $depth = 0;
        $namespaceDepth = 0;
        $namespace = '';
        $targetNamespace = $classRef->getNamespaceName();

        for ($i = 0, $count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token->line > $startLine) {
                break;
            }

            if ($token->id === T_NAMESPACE) {
                $imports = [];
                $namespace = '';
                $next = $tokens[++$i];
                if ($next->is([T_STRING, T_NAME_QUALIFIED])) {
                    $namespace = $next->text;
                    $next = $tokens[++$i];
                }
                if ($next->text === '{') {
                    $depth++;
                }
                $namespaceDepth = $depth;

                continue;
            }

            if ($token->is([ord('{'), T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->id === ord('}')) {
                $depth--;
            } elseif ($depth === $namespaceDepth && $namespace === $targetNamespace) {
                if ($token->id === T_CLASS && $token->line === $startLine && $tokens[$i + 1]->text === $classRef->getShortName()) {
                    break;
                }
                if ($token->id === T_USE && ! $tokens[$i + 1]->is([ord('('), T_FUNCTION, T_CONST])) {
                    $this->parseUseStatement($tokens, $i, $imports);
                }
            }
        }

        return $imports;
    }

    /**
     * @param  list<PhpToken>  $tokens
     * @param  array<string, string>  $imports
     */
    private function parseUseStatement(array $tokens, int &$index, array &$imports): void
    {
        $prefix = '';
        $name = '';
        $alias = null;
        $classImport = true;

        for (++$index; $index < count($tokens); $index++) {
            $token = $tokens[$index];
            if ($token->is([',', '}', ';'])) {
                if ($classImport && $name !== '') {
                    $fqcn = ltrim($prefix.$name, '\\');
                    $slash = strrpos($fqcn, '\\');
                    $shortName = $alias ?? ($slash === false ? $fqcn : substr($fqcn, $slash + 1));
                    $imports[strtolower($shortName)] = $fqcn;
                }
                if ($token->text === ';') {
                    return;
                }
                $name = '';
                $alias = null;
                $classImport = true;
            } elseif ($token->text === '{') {
                $prefix = $name;
                $name = '';
            } elseif ($token->id === T_AS) {
                $alias = $tokens[++$index]->text;
            } elseif ($token->is([T_FUNCTION, T_CONST])) {
                $classImport = false;
            } else {
                $name .= $token->text;
            }
        }
    }
}
