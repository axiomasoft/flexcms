<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Database;

use FlexCMS\Kernel\Json\JcsCanonicalizer;
use Illuminate\Database\ConnectionInterface;
use ReflectionClass;
use ReflectionMethod;

/**
 * Enforces zero-shared-transaction default boundaries between modules inside a shared database.
 * Vertical module classes are unconditionally rejected even if attributed or listed in an allowlist.
 */
final class LocalPortTransactionGuard
{
    private const array DEFAULT_FORBIDDEN_NAMESPACE_FRAGMENTS = [
        'Modules\\Verticals\\',
        '\\Verticals\\',
    ];

    private const array DEFAULT_FORBIDDEN_PATH_PREFIXES = [
        'modules/verticals/',
    ];

    /**
     * @param  class-string|string  $portClass
     * @param  array<array-key, mixed>  $allowlist
     *
     * @throws CrossModuleTransactionException
     */
    public static function refuseInsideTransaction(
        ConnectionInterface $db,
        string $portClass,
        string $method,
        array $allowlist = [],
        ?string $hmacSecret = null,
    ): void {
        if (! TransactionState::isOpen($db)) {
            return;
        }

        $normalizedClass = ltrim($portClass, '\\');
        if ($normalizedClass === '' || $method === '') {
            throw new CrossModuleTransactionException('Port class and method must be non-empty inside a transaction.');
        }

        if (self::isForbiddenVerticalClass($normalizedClass)) {
            throw new CrossModuleTransactionException(sprintf(
                'Vertical module port %s::%s is unconditionally forbidden inside a database transaction.',
                $normalizedClass,
                $method,
            ));
        }

        if ($hmacSecret === null || $hmacSecret === '') {
            throw new CrossModuleTransactionException('A trusted HMAC secret is required to verify the in-transaction allowlist.');
        }
        self::assertAllowlistSignature($allowlist, $hmacSecret);

        if (! class_exists($normalizedClass) && ! interface_exists($normalizedClass)) {
            throw new CrossModuleTransactionException(sprintf(
                'Port class "%s" does not exist and cannot be authorized inside a transaction.',
                $normalizedClass,
            ));
        }

        $reflectionClass = new ReflectionClass($normalizedClass);
        $filePath = $reflectionClass->getFileName();
        if (is_string($filePath)
            && self::matchesForbiddenPathPrefix(str_replace('\\', '/', $filePath), self::extractForbiddenPrefixes($allowlist))) {
            throw new CrossModuleTransactionException(sprintf(
                'Vertical module port %s::%s in forbidden path "%s" is unconditionally forbidden inside a database transaction.',
                $normalizedClass,
                $method,
                $filePath,
            ));
        }
        if (! $reflectionClass->hasMethod($method)) {
            throw new CrossModuleTransactionException(sprintf(
                'Method %s::%s does not exist and cannot be authorized inside a transaction.',
                $normalizedClass,
                $method,
            ));
        }

        $reflectionMethod = $reflectionClass->getMethod($method);
        $methodAttributed = self::hasInTransactionPortAttribute($reflectionMethod);
        $classAttributed = self::hasInTransactionPortAttribute($reflectionClass);

        if (! $methodAttributed && ! $classAttributed) {
            throw new CrossModuleTransactionException(sprintf(
                'Cross-module call %s::%s refused inside open transaction (missing #[InTransactionPort]).',
                $normalizedClass,
                $method,
            ));
        }

        if (! self::isAllowlistedPair($allowlist, $normalizedClass, $method)) {
            throw new CrossModuleTransactionException(sprintf(
                'Cross-module call %s::%s refused inside open transaction (not listed in allowlist).',
                $normalizedClass,
                $method,
            ));
        }
    }

    /**
     * Validates an allowlist manifest structure and rejects any vertical module exemption.
     *
     * @param  array<array-key, mixed>  $allowlist
     *
     * @throws CrossModuleTransactionException
     */
    public static function assertAllowlistValid(array $allowlist): void
    {
        $forbiddenPrefixes = self::extractForbiddenPrefixes($allowlist);
        foreach (self::extractEntries($allowlist) as $entry) {
            if (is_string($entry)) {
                $classPart = explode('::', ltrim($entry, '\\'), 2)[0];
                if ($classPart !== '' && self::isForbiddenVerticalClass($classPart)) {
                    throw new CrossModuleTransactionException(sprintf(
                        'Allowlist cannot exempt vertical port "%s".',
                        $entry,
                    ));
                }

                continue;
            }
            if (! is_array($entry)) {
                continue;
            }
            $port = isset($entry['port']) && is_string($entry['port']) ? ltrim($entry['port'], '\\') : '';
            $path = isset($entry['path']) && is_string($entry['path']) ? str_replace('\\', '/', $entry['path']) : '';

            if ($port !== '' && self::isForbiddenVerticalClass($port)) {
                throw new CrossModuleTransactionException(sprintf(
                    'Allowlist cannot exempt vertical port "%s".',
                    $port,
                ));
            }

            if ($path !== '' && self::matchesForbiddenPathPrefix($path, $forbiddenPrefixes)) {
                throw new CrossModuleTransactionException(sprintf(
                    'Allowlist cannot exempt forbidden path "%s".',
                    $path,
                ));
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $allowlist
     */
    public static function signAllowlist(array $allowlist, string $hmacSecret): string
    {
        if ($hmacSecret === '') {
            throw new CrossModuleTransactionException('HMAC secret for allowlist signing cannot be empty.');
        }

        $copy = $allowlist;
        unset($copy['signature']);

        $canonical = (new JcsCanonicalizer)->canonicalizeValue($copy, zeroFloat: true);

        return hash_hmac('sha256', $canonical, $hmacSecret);
    }

    /**
     * @param  array<array-key, mixed>  $allowlist
     */
    private static function assertAllowlistSignature(array $allowlist, string $hmacSecret): void
    {
        $sig = $allowlist['signature'] ?? null;
        if (! is_string($sig) || $sig === '') {
            throw new CrossModuleTransactionException('Allowlist signature is missing.');
        }

        $expected = self::signAllowlist($allowlist, $hmacSecret);
        if (! hash_equals($expected, $sig)) {
            throw new CrossModuleTransactionException('Allowlist signature verification failed.');
        }
    }

    private static function isForbiddenVerticalClass(string $className): bool
    {
        $normalized = ltrim($className, '\\');
        if (stripos($normalized, 'Verticals\\') === 0) {
            return true;
        }

        foreach (self::DEFAULT_FORBIDDEN_NAMESPACE_FRAGMENTS as $fragment) {
            if (stripos($normalized, $fragment) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  ReflectionClass<object>|ReflectionMethod  $target
     */
    private static function hasInTransactionPortAttribute(ReflectionClass|ReflectionMethod $target): bool
    {
        return $target->getAttributes(InTransactionPort::class) !== [];
    }

    /**
     * @param  array<array-key, mixed>  $allowlist
     * @return list<string>
     */
    private static function extractForbiddenPrefixes(array $allowlist): array
    {
        $prefixes = self::DEFAULT_FORBIDDEN_PATH_PREFIXES;
        if (isset($allowlist['forbidden_prefixes']) && is_array($allowlist['forbidden_prefixes'])) {
            foreach ($allowlist['forbidden_prefixes'] as $prefix) {
                if (is_string($prefix) && $prefix !== '') {
                    $prefixes[] = str_replace('\\', '/', $prefix);
                }
            }
        }

        return array_values(array_unique($prefixes));
    }

    /**
     * @param  array<array-key, mixed>  $allowlist
     * @return list<mixed>
     */
    private static function extractEntries(array $allowlist): array
    {
        if (array_key_exists('entries', $allowlist)) {
            return is_array($allowlist['entries']) ? array_values($allowlist['entries']) : [];
        }

        return array_values(array_filter($allowlist, is_int(...), ARRAY_FILTER_USE_KEY));
    }

    /**
     * @param  array<array-key, mixed>  $allowlist
     */
    private static function isAllowlistedPair(array $allowlist, string $portClass, string $method): bool
    {
        $forbiddenPrefixes = self::extractForbiddenPrefixes($allowlist);
        foreach (self::extractEntries($allowlist) as $entry) {
            if (is_string($entry)) {
                $entryNormalized = ltrim($entry, '\\');
                if ($entryNormalized === $portClass.'::'.$method) {
                    return true;
                }

                continue;
            }

            if (! is_array($entry)) {
                continue;
            }

            $entryPort = isset($entry['port']) && is_string($entry['port']) ? ltrim($entry['port'], '\\') : '';
            if ($entryPort !== $portClass) {
                continue;
            }

            $entryPath = isset($entry['path']) && is_string($entry['path']) ? str_replace('\\', '/', $entry['path']) : '';
            if ($entryPath !== '' && self::matchesForbiddenPathPrefix($entryPath, $forbiddenPrefixes)) {
                continue;
            }

            if (isset($entry['attribute']) && $entry['attribute'] !== 'InTransactionPort') {
                continue;
            }

            if (array_key_exists('method', $entry)) {
                if ($entry['method'] !== $method) {
                    continue;
                }

                return true;
            }

            if (isset($entry['methods']) && is_array($entry['methods']) && in_array($method, $entry['methods'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $forbiddenPrefixes
     */
    private static function matchesForbiddenPathPrefix(string $path, array $forbiddenPrefixes): bool
    {
        $normalized = ltrim($path, '/');
        foreach ($forbiddenPrefixes as $prefix) {
            $cleanPrefix = ltrim($prefix, '/');
            if ($cleanPrefix !== '' && (str_starts_with(strtolower($normalized), strtolower($cleanPrefix))
                || str_contains(strtolower($normalized), '/'.strtolower($cleanPrefix)))) {
                return true;
            }
        }

        return false;
    }
}
