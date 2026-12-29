<?php

declare(strict_types=1);

namespace AzGuard\Sources\Folder\Internal;

use FilesystemIterator;
use Packman\Attributes\Internal;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * @internal Recursive PHP file discovery and token-based class/enum resolution for folder-based panel discovery.
 */
#[Internal]
final class PhpFileScanner
{
    /**
     * Resolves the concrete class or enum declared in `$file` when its name and namespace match `$rootPath` and `$namespace`.
     *
     * @return array{class: class-string, kind: string}|null
     */
    public static function classIn(string $file, string $rootPath, ?string $namespace): ?array
    {
        $declared = self::declared($file);

        if ($declared === null || $declared['abstract'] || $declared['kind'] === 'interface' || $declared['kind'] === 'trait') {
            return null;
        }

        if ($declared['short'] !== basename($file, '.php')) {
            return null;
        }

        $relative = substr($file, strlen(rtrim($rootPath, '/')) + 1);
        $relativeName = str_replace('/', '\\', substr($relative, 0, -4));
        $relativeNamespace = str_replace('/', '\\', trim(dirname(str_replace('\\', '/', $relative)), '/'));
        $relativeNamespace = $relativeNamespace === '.' ? '' : $relativeNamespace;

        if ($namespace === null) {
            $matches = $relativeNamespace === ''
                || $declared['namespace'] === $relativeNamespace
                || str_ends_with($declared['namespace'], '\\'.$relativeNamespace);
            $class = $matches ? $declared['fqcn'] : null;
        } else {
            $expected = trim($namespace.'\\'.$relativeName, '\\');
            $class = $declared['fqcn'] === $expected ? $expected : null;
        }

        if ($class === null || ! class_exists($class)) {
            return null;
        }

        $reflection = new ReflectionClass($class);
        $reflectionFile = $reflection->getFileName();

        if ($reflection->isAbstract() || $reflectionFile === false || realpath($reflectionFile) !== realpath($file)) {
            return null;
        }

        return ['class' => $class, 'kind' => $reflection->isEnum() ? 'enum' : 'class'];
    }

    /**
     * Relative subdirectory group of `$file` under `$directory`, or empty string when directly inside `$directory`.
     */
    public static function group(string $file, string $directory): string
    {
        $relative = substr($file, strlen(rtrim($directory, '/')) + 1);
        $group = trim(str_replace('\\', '/', dirname($relative)), '/');

        return $group === '.' ? '' : $group;
    }

    /**
     * Sorted real paths of all regular PHP files in `$directory`, optionally scanning recursively,
     * rejecting symlinks and any path escaping `$root` (or `$directory` when `$root` is null).
     *
     * @return list<string>
     */
    public static function phpFiles(string $directory, bool $recursive, ?string $root = null): array
    {
        if (is_link($directory) || ! is_dir($directory)) {
            return [];
        }

        $dirReal = realpath($directory);
        $rootReal = $root === null ? $dirReal : realpath($root);

        if ($dirReal === false || $rootReal === false) {
            return [];
        }

        $boundary = rtrim($rootReal, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        if ($dirReal !== $rootReal && ! str_starts_with($dirReal, $boundary)) {
            return [];
        }

        $entries = $recursive
            ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dirReal, FilesystemIterator::SKIP_DOTS))
            : new FilesystemIterator($dirReal, FilesystemIterator::SKIP_DOTS);

        $resolved = [];

        foreach ($entries as $entry) {
            if (! $entry instanceof SplFileInfo || $entry->isLink() || ! $entry->isFile() || strtolower($entry->getExtension()) !== 'php') {
                continue;
            }

            $realPath = $entry->getRealPath();

            if ($realPath === false || ! str_starts_with($realPath, $boundary)) {
                continue;
            }

            $resolved[] = $realPath;
        }

        sort($resolved, SORT_STRING);

        return $resolved;
    }

    /**
     * @return array{namespace: string, short: string, fqcn: string, abstract: bool, kind: string}|null
     */
    private static function declared(string $file): ?array
    {
        $tokens = token_get_all((string) file_get_contents($file));
        $namespace = '';
        $abstract = false;

        foreach ($tokens as $index => $token) {
            if (! is_array($token)) {
                continue;
            }

            if ($token[0] === T_NAMESPACE) {
                $namespace = self::qualified($tokens, $index);
            }

            if ($token[0] === T_ABSTRACT) {
                $abstract = true;
            }

            if (! in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
                continue;
            }

            $previous = self::previous($tokens, $index);

            if (is_array($previous) && $previous[0] === T_NEW) {
                continue;
            }

            $name = self::nextName($tokens, $index);

            if ($name === null) {
                continue;
            }

            return [
                'namespace' => $namespace,
                'short' => $name,
                'fqcn' => $namespace === '' ? $name : $namespace.'\\'.$name,
                'abstract' => $abstract,
                'kind' => match ($token[0]) {
                    T_INTERFACE => 'interface',
                    T_TRAIT => 'trait',
                    T_ENUM => 'enum',
                    default => 'class',
                },
            ];
        }

        return null;
    }

    /**
     * @param  list<array<int, int|string>|string>  $tokens
     */
    private static function qualified(array $tokens, int $index): string
    {
        $name = '';

        for ($cursor = $index + 1, $count = count($tokens); $cursor < $count; $cursor++) {
            $token = $tokens[$cursor];

            if ($token === ';' || $token === '{') {
                break;
            }

            if (is_array($token) && in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                $name .= ltrim((string) $token[1], '\\');
            }

            if ($token === '\\') {
                $name .= '\\';
            }
        }

        return trim($name, '\\');
    }

    /**
     * @param  list<array<int, int|string>|string>  $tokens
     */
    private static function nextName(array $tokens, int $index): ?string
    {
        for ($cursor = $index + 1, $count = count($tokens); $cursor < $count; $cursor++) {
            $token = $tokens[$cursor];

            if (is_array($token) && $token[0] === T_STRING) {
                return (string) $token[1];
            }

            if (is_array($token) && $token[0] === T_WHITESPACE) {
                continue;
            }

            return null;
        }

        return null;
    }

    /**
     * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens  as token_get_all() returns them
     * @return array{0: int, 1: string, 2: int}|string|null
     */
    private static function previous(array $tokens, int $index): array|string|null
    {
        for ($cursor = $index - 1; $cursor >= 0; $cursor--) {
            $token = $tokens[$cursor];

            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $token;
        }

        return null;
    }
}
