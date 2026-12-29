<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** What a search driver is asked: the text in one channel of one space, a page after the cursor of the previous answer. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class SearchQuery
{
    public function __construct(
        public SpaceId $space,
        public string $channelId,
        public string $text,
        public int $limit = 20,
        public ?string $cursor = null,
    ) {}
}
