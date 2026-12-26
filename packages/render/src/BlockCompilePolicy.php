<?php

declare(strict_types=1);

namespace FlexCMS\Render;

/**
 * Host-supplied compile policy for block public data reader namespaces.
 */
final readonly class BlockCompilePolicy
{
    /** @param list<string> $forbiddenNamespacePrefixes */
    public function __construct(
        public array $forbiddenNamespacePrefixes = [],
    ) {}

    public function isForbidden(string $className): bool
    {
        $normalized = ltrim($className, '\\');
        foreach ($this->forbiddenNamespacePrefixes as $prefix) {
            $normPrefix = ltrim($prefix, '\\');
            if ($normPrefix !== '' && str_starts_with($normalized, $normPrefix)) {
                return true;
            }
        }

        return false;
    }
}
