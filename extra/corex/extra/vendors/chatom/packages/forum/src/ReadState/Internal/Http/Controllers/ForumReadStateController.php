<?php

declare(strict_types=1);

namespace Chatom\Forum\ReadState\Internal\Http\Controllers;

use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Http\Concerns\ResolvesForumSpace;
use Chatom\Forum\Internal\Services\ForumOperations;
use Chatom\Forum\ReadState\Internal\Data\MarkTopicReadCommand;
use Chatom\Forum\ReadState\Internal\Http\Requests\MarkTopicReadRequest;
use Chatom\Forum\ReadState\Internal\Http\Resources\ForumTopicReadStateResource;
use Chatom\Forum\ReadState\Internal\Models\ForumTopicUserState;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Http\Concerns\ResolvesChatomHttp;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller as HttpController;
use Packman\Attributes\Internal;

/**
 * Thin HTTP entry for forum topic read-tracking. The single write (POST
 * /forum/topics/{slug}/read) goes through the forum.mark-read operation (the only transactional
 * boundary); its Authorize stage checks the member path
 * (ForumReadStateAuthorization::canRead) — the reader must be an active MEMBER of the
 * topic channel, a non-member gets a 403 (a no-actor request 401s at the chatom.user
 * middleware). No Eloquent calls live here: the topic is resolved through the read
 * repository and the channel through the channel service.
 */
#[Internal]
final class ForumReadStateController extends HttpController
{
    use ResolvesChatomHttp, ResolvesForumSpace {
        ResolvesForumSpace::space insteadof ResolvesChatomHttp;
    }

    public function __construct(
        private readonly ForumOperations $operations,
        private readonly ForumTopicReadRepository $topics,
    ) {}

    /**
     * Advance the acting viewer's read watermark on a topic FORWARD-ONLY. The body
     * carries either post_number or message_id; a message_id not in the topic is a 422
     * (the operation's guard). Membership on the topic channel is required — a non-member
     * gets a 403.
     */
    public function store(MarkTopicReadRequest $request, string $slug): JsonResponse
    {
        $topic = $this->resolveTopic($slug);
        $channel = $this->forumChannel($request, (string) $topic->channel_id, ChannelNotFoundException::forMessage("Unknown forum topic [{$slug}]."));

        $reader = $this->actor($request);

        $state = $this->operations->runFor(ForumTopicUserState::class, ForumPlugin::MARK_READ, $reader, new MarkTopicReadCommand(
            channel: $channel,
            reader: $reader,
            postNumber: $request->postNumber(),
            messageId: $request->messageId(),
        ));

        return ForumTopicReadStateResource::make($state)->response();
    }

    /**
     * Resolve a route-bound topic by slug through the read repository, 404 on absence.
     * The controller never queries Eloquent directly.
     */
    private function resolveTopic(string $slug): ForumTopic
    {
        $topic = $this->topics->findBySlug($slug);

        if (! $topic instanceof ForumTopic) {
            throw ChannelNotFoundException::forMessage("Unknown forum topic [{$slug}].");
        }

        return $topic;
    }
}
