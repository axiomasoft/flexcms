<?php

declare(strict_types=1);

namespace Chatom\Spaces\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class SpaceView
{
    /**
     * @param  list<string>  $features
     * @param  list<string>  $channelTypes
     */
    public function __construct(
        public SpaceId $id,
        public array $features,
        public array $channelTypes,
    ) {}
}
