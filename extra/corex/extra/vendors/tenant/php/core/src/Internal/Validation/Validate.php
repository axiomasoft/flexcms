<?php

declare(strict_types=1);

namespace Tenant\Internal\Validation;

use InvalidArgumentException;
use Packman\Attributes\Internal;
use Tenant\Data\Context\ExtensionRef;

#[Internal]
final class Validate
{
    public static function isQualifiedId(string $value): bool
    {
        return strlen($value) <= 128 && preg_match('/^[a-z][a-z0-9._-]*:[a-z][a-z0-9._\/-]*$/D', $value) === 1;
    }

    /**
     * @param  list<ExtensionRef>  $actual
     * @param  list<ExtensionRef>  $expected
     */
    public static function sameExtensions(array $actual, array $expected): bool
    {
        if ($actual === $expected) {
            return true;
        }
        if (count($actual) !== count($expected)) {
            return false;
        }

        $inOrder = true;
        foreach ($expected as $index => $reference) {
            $candidate = $actual[$index];
            if ($candidate === $reference) {
                continue;
            }
            if ($candidate->type !== $reference->type) {
                $inOrder = false;

                break;
            }
            if (! self::sameExtension($candidate, $reference)) {
                return false;
            }
        }

        if ($inOrder) {
            return true;
        }

        $byType = [];
        foreach ($actual as $extension) {
            if (isset($byType[$extension->type])) {
                return false;
            }
            $byType[$extension->type] = $extension;
        }

        foreach ($expected as $reference) {
            $other = $byType[$reference->type] ?? null;
            if ($other === null || ! self::sameExtension($other, $reference)) {
                return false;
            }
            unset($byType[$reference->type]);
        }

        return true;
    }

    private static function sameExtension(ExtensionRef $actual, ExtensionRef $expected): bool
    {
        if ($actual === $expected) {
            return true;
        }
        if ($actual->type !== $expected->type || $actual->version !== $expected->version || $actual->required !== $expected->required) {
            return false;
        }
        $actualRefs = $actual->refs;
        $expectedRefs = $expected->refs;
        if ($actualRefs === $expectedRefs) {
            return true;
        }
        if (count($actualRefs) !== count($expectedRefs)) {
            return false;
        }

        // Maps have no insertion order semantics; opaque values never undergo numeric coercion.
        return array_all(
            $expectedRefs,
            static fn (string $value, int|string $key): bool => array_key_exists($key, $actualRefs) && $actualRefs[$key] === $value,
        );
    }

    /**
     * @param  array<mixed>  $extensions
     * @return list<ExtensionRef>
     */
    public static function extensions(array $extensions): array
    {
        if (! array_is_list($extensions) || count($extensions) > 16) {
            throw new InvalidArgumentException('Invalid extensions');
        }
        $seen = [];
        $detached = [];
        foreach ($extensions as $extension) {
            if (! $extension instanceof ExtensionRef || isset($seen[$extension->type])) {
                throw new InvalidArgumentException('Invalid extension');
            }
            $seen[$extension->type] = true;
            $detached[] = $extension;
        }

        return $detached;
    }

    /**
     * @param  array<mixed>  $refs
     * @return array<string, string>
     */
    public static function refs(array $refs): array
    {
        $detached = [];
        foreach ($refs as $key => $value) {
            if (! is_string($key) || ! is_string($value) || strlen($key) > 48 || preg_match('/^[a-z][a-zA-Z0-9]*$/D', $key) !== 1 || $value === '' || strlen($value) > 128 || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new InvalidArgumentException('Invalid extension reference');
            }
            $detached[$key] = $value;
        }

        return $detached;
    }
}
