<?php

declare(strict_types=1);

namespace Flex\Content\Data;

final readonly class PreviewOptions
{
    public function __construct(public ?string $cacheStore) {}

    /** Preview tickets must outlive a request, even before a database cache is migrated. */
    public function store(string $default): string
    {
        return $this->cacheStore ?? match ($default) {
            'database', 'array', 'null', '' => 'file',
            default => $default,
        };
    }
}
