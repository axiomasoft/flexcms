<?php

declare(strict_types=1);

namespace Chatom\Forum\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Enums\ForumSearchOrder;
use Chatom\Forum\Topics\Internal\Services\ForumReadInput;
use Chatom\Spaces\Data\SpaceId;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ForumSearchQuery
{
    public string $term;

    public function __construct(
        public SpaceId $space,
        public ActorRef $viewer,
        string $term = '',
        public ?string $categorySlug = null,
        public ?string $tagSlug = null,
        public ?ActorRef $author = null,
        public ?bool $solved = null,
        public ForumSearchOrder $sort = ForumSearchOrder::Recent,
        public ?string $cursor = null,
        public int $limit = 20,
    ) {
        $this->term = trim($term);

        if (! mb_check_encoding($this->term, 'UTF-8') || mb_strlen($this->term) > 255) {
            throw new InvalidArgumentException('Forum search term must be UTF-8 and at most 255 characters.');
        }
        ForumReadInput::slug($categorySlug);
        ForumReadInput::slug($tagSlug);
        ForumReadInput::limit($limit);
    }
}
