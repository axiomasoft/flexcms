<?php

declare(strict_types=1);

namespace Flex\Publication\Contracts;

/** Release-scoped public projections (pages and search). Invalidate by changing release or epoch. */
interface PageCache
{
    /** @return ?array<string, mixed> */
    public function get(string $key): ?array;

    /** @param array<string, mixed> $value */
    public function put(string $key, array $value): void;

    public function has(string $key): bool;
}
