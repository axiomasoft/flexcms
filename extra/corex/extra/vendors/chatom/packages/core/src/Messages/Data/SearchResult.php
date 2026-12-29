<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** The ids a search driver found, best first, and the cursor of the next page (null at the end). */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class SearchResult
{
    /** @param list<string> $messageIds */
    public function __construct(
        public array $messageIds,
        public ?string $nextCursor = null,
    ) {}
}
