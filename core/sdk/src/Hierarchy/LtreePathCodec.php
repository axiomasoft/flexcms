<?php

declare(strict_types=1);

namespace Flex\Sdk\Hierarchy;

use InvalidArgumentException;

/**
 * Product-neutral PostgreSQL ltree path codec and cycle-safe hierarchy primitive.
 * Scope paths cross process boundaries. Validate the public representation before using it.
 */
final class LtreePathCodec
{
    public const int MAX_LABEL_LENGTH = 255;

    public const int DEFAULT_MAX_DEPTH = 64;

    private const string LABEL_PATTERN = '/\A[A-Za-z0-9_]{1,255}\z/D';

    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/iD';

    public static function validateLabel(string $label): string
    {
        if (preg_match(self::LABEL_PATTERN, $label) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid ltree label "%s".', $label));
        }

        return $label;
    }

    public static function validatePath(string $path, int $maxDepth = self::DEFAULT_MAX_DEPTH): string
    {
        self::decode($path, $maxDepth);

        return $path;
    }

    /**
     * @param  array<mixed>  $labels
     */
    public static function encode(array $labels, int $maxDepth = self::DEFAULT_MAX_DEPTH): string
    {
        if ($labels === [] || ! array_is_list($labels)) {
            throw new InvalidArgumentException('ltree path requires a non-empty list of labels.');
        }

        if (count($labels) > $maxDepth) {
            throw new InvalidArgumentException(sprintf('ltree path depth %d exceeds maximum %d.', count($labels), $maxDepth));
        }

        foreach ($labels as $label) {
            if (! is_string($label)) {
                throw new InvalidArgumentException('ltree path labels must be strings.');
            }
            self::validateLabel($label);
        }

        return implode('.', $labels);
    }

    /**
     * @return non-empty-list<string>
     */
    public static function decode(string $path, int $maxDepth = self::DEFAULT_MAX_DEPTH): array
    {
        // Bound allocation before splitting a path supplied by another process.
        if ($maxDepth < 1 || strlen($path) >= $maxDepth * (self::MAX_LABEL_LENGTH + 1)) {
            throw new InvalidArgumentException('ltree path exceeds the configured size limit.');
        }

        if ($path === '' || str_starts_with($path, '.') || str_ends_with($path, '.') || str_contains($path, '..')) {
            throw new InvalidArgumentException(sprintf('Invalid ltree path "%s".', $path));
        }

        $parts = explode('.', $path);
        if (count($parts) > $maxDepth) {
            throw new InvalidArgumentException(sprintf('ltree path depth %d exceeds maximum %d.', count($parts), $maxDepth));
        }

        foreach ($parts as $label) {
            self::validateLabel($label);
        }

        return $parts;
    }

    public static function depth(string $path, int $maxDepth = self::DEFAULT_MAX_DEPTH): int
    {
        return count(self::decode($path, $maxDepth));
    }

    public static function parentPath(string $path, int $maxDepth = self::DEFAULT_MAX_DEPTH): ?string
    {
        $labels = self::decode($path, $maxDepth);
        if (count($labels) === 1) {
            return null;
        }

        array_pop($labels);

        return implode('.', $labels);
    }

    public static function leafLabel(string $path, int $maxDepth = self::DEFAULT_MAX_DEPTH): string
    {
        $labels = self::decode($path, $maxDepth);

        return $labels[count($labels) - 1];
    }

    public static function appendChild(string $parentPath, string $childLabel, int $maxDepth = self::DEFAULT_MAX_DEPTH): string
    {
        self::validateLabel($childLabel);
        self::validatePath($parentPath, $maxDepth - 1);

        return $parentPath.'.'.$childLabel;
    }

    public static function isAncestorOf(string $ancestorPath, string $descendantPath, int $maxDepth = self::DEFAULT_MAX_DEPTH): bool
    {
        $ancestor = self::validatePath($ancestorPath, $maxDepth);
        $descendant = self::validatePath($descendantPath, $maxDepth);

        return self::contains($ancestor, $descendant);
    }

    /** Both inputs have already passed the same depth and label checks. */
    private static function contains(string $ancestor, string $descendant): bool
    {
        return $ancestor === $descendant || str_starts_with($descendant, $ancestor.'.');
    }

    public static function isDescendantOf(string $descendantPath, string $ancestorPath, int $maxDepth = self::DEFAULT_MAX_DEPTH): bool
    {
        return self::isAncestorOf($ancestorPath, $descendantPath, $maxDepth);
    }

    /**
     * Computes the new path for a node moved to a new parent while rejecting cycles.
     */
    public static function reparentPath(string $nodePath, ?string $newParentPath, int $maxDepth = self::DEFAULT_MAX_DEPTH): string
    {
        $leaf = self::leafLabel($nodePath, $maxDepth);

        if ($newParentPath === null) {
            return $leaf;
        }

        $validatedTarget = self::validatePath($newParentPath, $maxDepth - 1);
        if (self::contains($nodePath, $validatedTarget)) {
            throw new InvalidArgumentException(sprintf(
                'Cannot reparent ltree node "%s" beneath its own subtree "%s".',
                $nodePath,
                $validatedTarget,
            ));
        }

        return $validatedTarget.'.'.$leaf;
    }

    /**
     * Rewrites a descendant path when an ancestor subtree root moves from $oldSubtreeRoot to $newSubtreeRoot.
     */
    public static function rewriteDescendantPath(
        string $descendantPath,
        string $oldSubtreeRoot,
        string $newSubtreeRoot,
        int $maxDepth = self::DEFAULT_MAX_DEPTH,
    ): string {
        $descendant = self::validatePath($descendantPath, $maxDepth);
        $oldRoot = self::validatePath($oldSubtreeRoot, $maxDepth);
        $newRoot = self::validatePath($newSubtreeRoot, $maxDepth);

        if (! self::contains($oldRoot, $descendant)) {
            throw new InvalidArgumentException(sprintf('Path "%s" is not inside subtree "%s".', $descendant, $oldRoot));
        }

        if ($descendant === $oldRoot) {
            return $newRoot;
        }

        $suffix = substr($descendant, strlen($oldRoot) + 1);
        $rewritten = $newRoot.'.'.$suffix;

        return self::validatePath($rewritten, $maxDepth);
    }

    public static function uuidToLabel(string $uuid, string $prefix = 'n_'): string
    {
        if (preg_match(self::UUID_PATTERN, $uuid) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid UUID "%s" for ltree label.', $uuid));
        }

        return self::validateLabel($prefix.strtolower(str_replace('-', '', $uuid)));
    }

    public static function lqueryDescendants(string $path, int $maxDepth = self::DEFAULT_MAX_DEPTH): string
    {
        return self::validatePath($path, $maxDepth).'.*';
    }
}
