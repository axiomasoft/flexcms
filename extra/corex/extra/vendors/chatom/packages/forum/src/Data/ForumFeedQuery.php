<?php

declare(strict_types=1);

namespace Chatom\Forum\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Enums\ForumFeedOrder;
use Chatom\Forum\Topics\Internal\Services\ForumReadInput;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ForumFeedQuery
{
    public function __construct(
        public SpaceId $space,
        public ActorRef $viewer,
        public ?string $categorySlug = null,
        public ?string $tagSlug = null,
        public ForumFeedOrder $sort = ForumFeedOrder::New,
        public ?string $cursor = null,
        public int $limit = 20,
    ) {
        ForumReadInput::slug($categorySlug);
        ForumReadInput::slug($tagSlug);
        ForumReadInput::limit($limit);
    }
}
