<?php

declare(strict_types=1);

namespace AzGuard\Panels\Internal;

use Closure;
use Packman\Attributes\Internal;
use ReflectionFunction;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;

/**
 * @internal Reflection-based closure-to-contract variance validation for panel hook and pipe slots.
 */
#[Internal]
final class ClosureSignatureValidator
{
    /**
     * Checks a closure given to a hook or pipe slot against the one method of the slot's contract: the same number of
     * parameters, each declared with a type that accepts what the contract passes, and a declared return type that the
     * contract accepts. A closure that passes is called positionally, never by parameter name.
     *
     * @param  Closure(mixed...): mixed  $closure
     * @param  class-string  $contract
     * @return string|null what does not match, or null when the closure fits the method
     */
    public static function mismatch(Closure $closure, string $contract, string $method): ?string
    {
        $expected = new ReflectionMethod($contract, $method);
        $actual = new ReflectionFunction($closure);
        $parameters = $expected->getParameters();

        if ($actual->getNumberOfParameters() !== count($parameters)) {
            return 'it takes '.$actual->getNumberOfParameters().' parameters, the contract has '.count($parameters);
        }

        foreach ($actual->getParameters() as $position => $parameter) {
            $problem = self::slotParameter($parameter, $parameters[$position]);

            if ($problem !== null) {
                return 'parameter '.($position + 1).' '.$problem;
            }
        }

        return self::slotReturn($actual->getReturnType(), $expected->getReturnType());
    }

    private static function slotParameter(ReflectionParameter $declared, ReflectionParameter $expected): ?string
    {
        $wanted = (string) $expected->getType();
        $type = $declared->getType();

        if ($type === null) {
            return 'has no declared type, the contract passes '.$wanted;
        }

        if ($declared->isVariadic() || ! self::slotAccepts($type, (string) $expected->getType())) {
            return 'is declared '.$type.', the contract passes '.$wanted;
        }

        return null;
    }

    private static function slotReturn(?ReflectionType $declared, ?ReflectionType $expected): ?string
    {
        $wanted = (string) $expected;

        if ($declared === null) {
            return 'the return type is not declared, the contract returns '.$wanted;
        }

        foreach (self::slotMembers($declared) as $member) {
            if (! self::slotSubtype($member, $wanted)) {
                return 'the return type is '.$declared.', the contract returns '.$wanted;
            }
        }

        return null;
    }

    /** Whether a parameter of the declared type takes a value of the type the contract passes. */
    private static function slotAccepts(ReflectionType $declared, string $passed): bool
    {
        if ($declared instanceof ReflectionIntersectionType) {
            return array_all($declared->getTypes(), static fn (ReflectionType $member): bool => self::slotAccepts($member, $passed));
        }

        return array_any(self::slotMembers($declared), static fn (string $member): bool => self::slotSubtype($passed, $member));
    }

    /** @return list<string> */
    private static function slotMembers(ReflectionType $type): array
    {
        if ($type instanceof ReflectionUnionType) {
            return array_values(array_map(static fn (ReflectionType $member): string => (string) $member, $type->getTypes()));
        }

        if ($type instanceof ReflectionNamedType && $type->allowsNull() && $type->getName() !== 'mixed' && $type->getName() !== 'null') {
            return [$type->getName(), 'null'];
        }

        return [(string) $type];
    }

    /** Whether every value of type `$sub` is a value of type `$super`. */
    private static function slotSubtype(string $sub, string $super): bool
    {
        $sub = ltrim($sub, '?\\');
        $super = ltrim($super, '?\\');

        if ($sub === $super || $super === 'mixed' || $sub === 'never') {
            return true;
        }

        if ($super === 'callable') {
            return $sub === Closure::class;
        }

        if ($super === 'object') {
            return class_exists($sub) || interface_exists($sub) || enum_exists($sub);
        }

        return (class_exists($sub) || interface_exists($sub) || enum_exists($sub)) && is_a($sub, $super, true);
    }
}
