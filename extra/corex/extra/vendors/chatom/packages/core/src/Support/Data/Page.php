<?php

declare(strict_types=1);

namespace Chatom\Support\Data;

use Packman\Attributes\Api;

/**
 * @template-covariant T of object
 */
#[Api(since: '1.0')]
final readonly class Page
{
    /** @param list<T> $items */
    public function __construct(public array $items, public ?string $nextCursor = null) {}

    public function hasMore(): bool
    {
        return $this->nextCursor !== null;
    }
}
