<?php

declare(strict_types=1);

namespace FlexCMS\Render\Internal;

use DomainException;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Enforces declared root containment, symlink rejection, exact case, and traversal guards.
 */
final class PathGuard
{
    private static int $directoryScans = 0;

    public static function directoryScanCount(): int
    {
        return self::$directoryScans;
    }

    public static function resetDirectoryScanCount(): void
    {
        self::$directoryScans = 0;
    }

    /**
     * Resolves a pre-verified relative file path directly without directory enumeration.
     */
    public static function resolveTrustedRelativeFile(string $root, string $relativePath): string
    {
        $clean = self::assertSafeRelativePath($relativePath);
        if ($root === '' || is_link($root) || ! is_dir($root)) {
            throw new DomainException("invalid_root:{$root}");
        }

        $realRoot = realpath($root);
        if ($realRoot === false) {
            throw new DomainException("invalid_root:{$root}");
        }

        $current = $realRoot;
        foreach (explode('/', $clean) as $segment) {
            $current .= DIRECTORY_SEPARATOR.$segment;
            if (is_link($current)) {
                throw new DomainException("symlink_forbidden:{$relativePath}");
            }
        }

        if (! is_file($current)) {
            throw new DomainException("missing_file:{$relativePath}");
        }

        $realTarget = realpath($current);
        if ($realTarget === false || ! str_starts_with($realTarget, $realRoot.DIRECTORY_SEPARATOR)) {
            throw new DomainException("path_escape:{$relativePath}");
        }

        return $realTarget;
    }

    public static function assertSafeRelativePath(string $relativePath): string
    {
        if (
            $relativePath === ''
            || str_contains($relativePath, "\0")
            || str_starts_with($relativePath, '/')
            || str_contains($relativePath, '\\')
            || str_contains($relativePath, '://')
        ) {
            throw new DomainException("invalid_path:{$relativePath}");
        }

        $segments = explode('/', $relativePath);
        foreach ($segments as $segment) {
            if (in_array($segment, ['', '.', '..'], true)) {
                throw new DomainException("path_traversal:{$relativePath}");
            }
        }

        return $relativePath;
    }

    /**
     * @param  list<string>  $allowedRoots
     */
    public static function assertAllowedRoot(string $root, array $allowedRoots): string
    {
        if ($root === '' || is_link($root) || ! is_dir($root)) {
            throw new DomainException("invalid_root:{$root}");
        }

        $realRoot = realpath($root);
        if ($realRoot === false) {
            throw new DomainException("invalid_root:{$root}");
        }

        foreach ($allowedRoots as $allowed) {
            if (is_link($allowed) || ! is_dir($allowed)) {
                continue;
            }
            $realAllowed = realpath($allowed);
            if ($realAllowed === false) {
                continue;
            }
            if ($realRoot === $realAllowed || str_starts_with($realRoot, $realAllowed.DIRECTORY_SEPARATOR)) {
                return $realRoot;
            }
        }

        throw new DomainException("outside_allowed_roots:{$root}");
    }

    /**
     * @param  list<string>  $allowedRoots
     */
    public static function resolveWithinRoot(string $root, string $relativePath, array $allowedRoots): string
    {
        $clean = self::assertSafeRelativePath($relativePath);
        $realRoot = self::assertAllowedRoot($root, $allowedRoots);
        $current = $realRoot;

        foreach (explode('/', $clean) as $segment) {
            self::$directoryScans++;
            $entries = scandir($current);
            if ($entries === false || ! in_array($segment, $entries, true)) {
                $lower = strtolower($segment);
                foreach ($entries === false ? [] : $entries as $candidate) {
                    if ($candidate !== '.' && $candidate !== '..' && strtolower($candidate) === $lower) {
                        throw new DomainException("case_mismatch:{$relativePath}");
                    }
                }
                throw new DomainException("missing_file:{$relativePath}");
            }

            $current .= DIRECTORY_SEPARATOR.$segment;
            if (is_link($current)) {
                throw new DomainException("symlink_forbidden:{$relativePath}");
            }
        }

        if (! is_file($current)) {
            throw new DomainException("missing_file:{$relativePath}");
        }

        $realTarget = realpath($current);
        if ($realTarget === false || ! str_starts_with($realTarget, $realRoot.DIRECTORY_SEPARATOR)) {
            throw new DomainException("path_escape:{$relativePath}");
        }

        return $realTarget;
    }

    /**
     * Recursively enumerates relative file paths in $dir while rejecting symlinks and case collisions.
     *
     * @param  list<string>  $allowedRoots
     * @return list<string>
     */
    public static function scanFiles(string $dir, string $root, array $allowedRoots): array
    {
        $realRoot = self::assertAllowedRoot($root, $allowedRoots);
        if (is_link($dir)) {
            throw new DomainException("symlink_forbidden:{$dir}");
        }
        if (! is_dir($dir)) {
            return [];
        }

        $realDir = realpath($dir);
        if ($realDir === false || ($realDir !== $realRoot && ! str_starts_with($realDir, $realRoot.DIRECTORY_SEPARATOR))) {
            throw new DomainException("path_escape:{$dir}");
        }

        $files = [];
        $seenLower = [];
        self::$directoryScans++;
        /** @var RecursiveIteratorIterator<RecursiveDirectoryIterator> $iterator */
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($realDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $entry) {
            /** @var \SplFileInfo $entry */
            $pathname = $entry->getPathname();
            if ($entry->isLink() || is_link($pathname)) {
                throw new DomainException('symlink_forbidden:'.substr($pathname, strlen($realDir) + 1));
            }
            if ($entry->isDir()) {
                self::$directoryScans++;

                continue;
            }
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($pathname, strlen($realDir) + 1));
            $lower = strtolower($relative);
            if (isset($seenLower[$lower])) {
                throw new DomainException("case_collision:{$relative}");
            }
            $seenLower[$lower] = true;
            $files[] = $relative;
        }

        sort($files, SORT_STRING);

        return $files;
    }
}
