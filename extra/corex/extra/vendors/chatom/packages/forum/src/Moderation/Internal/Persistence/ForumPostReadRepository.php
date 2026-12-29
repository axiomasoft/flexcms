<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\ViewerMessageHistory;
use Chatom\Messages\Enums\MessageHistoryOrder;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Data\Page;
use Packman\Attributes\Internal;

/** Core filters before keyset pagination; Forum explicitly preserves created_at DESC, id DESC. */
#[Internal]
final readonly class ForumPostReadRepository
{
    public function __construct(private ViewerMessageReader $messages) {}

    /** @return Page<MessageView> */
    public function history(string $channelId, ActorRef $viewer, ?string $cursor = null, int $limit = 50, ?string $space = null): Page
    {
        return $this->messages->history(new ViewerMessageHistory(
            SpaceId::from($space ?? 'default'), ChannelId::from($channelId), $viewer,
            MessageHistoryOrder::CreatedAtDescending, $cursor, $limit,
        ));
    }
}
