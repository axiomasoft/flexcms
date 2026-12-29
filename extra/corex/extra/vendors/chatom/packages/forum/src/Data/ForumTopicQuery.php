<?php

declare(strict_types=1);

namespace Chatom\Forum\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Topics\Internal\Services\ForumReadInput;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ForumTopicQuery
{
    public function __construct(public SpaceId $space, public ActorRef $viewer, public string $slug)
    {
        ForumReadInput::slug($slug, canonical: true);
    }
}
