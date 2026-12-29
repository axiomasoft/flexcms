<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Data;

use Chatom\Members\Models\ChannelMember;
use Illuminate\Database\Eloquent\Builder;
use Packman\Attributes\Internal;

/**
 * Criteria for a cursor-paginated channel listing.
 */
#[Internal]
final readonly class QueryChannelsInput
{
    /**
     * @param  Builder<ChannelMember>|list<string>|null  $channelIds  the channels the reader may view (the HTTP layer's
     *                                                                viewable set); null lists every member channel
     */
    public function __construct(
        public ?string $type = null,
        public ?string $space = null,
        public bool $includeArchived = false,
        public ?string $cursor = null,
        public int $limit = 50,
        public Builder|array|null $channelIds = null,
    ) {}
}
