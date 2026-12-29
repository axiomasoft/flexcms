<?php

declare(strict_types=1);

namespace AzGuard\Policies\Internal;

use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Policies\Decides;
use AzGuard\Policies\PolicyFor;
use BackedEnum;
use Packman\Attributes\Internal;
use ReflectionClass;
use ReflectionEnum;
use ReflectionMethod;
use UnitEnum;

/**
 * @internal Single source of truth for reflecting and validating `#[PolicyFor]` and `#[Decides]` attributes
 * on policy classes.
 */
#[Internal]
final class PolicyAttributeReader
{
    /**
     * Reads and validates `#[PolicyFor]` on a policy class, always requiring a string-backed permission enum.
     *
     * @param  class-string  $class
     * @return class-string<BackedEnum>|null
     *
     * @throws DefinitionException
     */
    public static function policyFor(string $class, string $panel): ?string
    {
        $attributes = new ReflectionClass($class)->getAttributes(PolicyFor::class);

        if ($attributes === []) {
            return null;
        }

        $enum = $attributes[0]->newInstance()->permissions;

        if (! enum_exists($enum) || ! is_subclass_of($enum, BackedEnum::class) || new ReflectionEnum($enum)->getBackingType()?->getName() !== 'string') {
            throw new DefinitionException(
                'Panel "'.$panel.'": '.$class.' declares #[PolicyFor] for '.json_encode($enum).', which is not a string-backed permission enum.',
            );
        }

        return $enum;
    }

    /**
     * Returns every `(method, permission)` pair declared via `#[Decides]` on public non-static methods of `$class`.
     *
     * When `$ownOnly` is true, inherited methods and magic `__*` methods are excluded.
     *
     * @param  class-string  $class
     * @return list<array{method: string, permission: UnitEnum|string}>
     */
    public static function decides(string $class, bool $ownOnly = true): array
    {
        $entries = [];

        foreach (new ReflectionClass($class)->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic()) {
                continue;
            }

            if ($ownOnly && ($method->getDeclaringClass()->getName() !== $class || str_starts_with($method->getName(), '__'))) {
                continue;
            }

            foreach ($method->getAttributes(Decides::class) as $attribute) {
                $entries[] = [
                    'method' => $method->getName(),
                    'permission' => $attribute->newInstance()->permission,
                ];
            }
        }

        return $entries;
    }

    /**
     * Returns the case name of a string-backed enum whose backing value equals `$permission`, or null if absent.
     *
     * @param  class-string<BackedEnum>  $enum
     */
    public static function enumCaseName(string $enum, string $permission): ?string
    {
        foreach (new ReflectionEnum($enum)->getCases() as $case) {
            if ($case->getBackingValue() === $permission) {
                return $case->getName();
            }
        }

        return null;
    }
}
