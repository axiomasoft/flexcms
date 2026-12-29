<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Http\Controllers;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Http\Concerns\ResolvesForumSpace;
use Chatom\Forum\Internal\Pipeline\Facts\ModeratedPost;
use Chatom\Forum\Internal\Services\ForumOperations;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Moderation\Internal\Data\FlagPostCommand;
use Chatom\Forum\Moderation\Internal\Data\HidePostCommand;
use Chatom\Forum\Moderation\Internal\Data\ResolveFlagCommand;
use Chatom\Forum\Moderation\Internal\Data\RestorePostCommand;
use Chatom\Forum\Moderation\Internal\Http\Requests\FlagPostRequest;
use Chatom\Forum\Moderation\Internal\Http\Requests\HidePostRequest;
use Chatom\Forum\Moderation\Internal\Http\Requests\ResolveFlagRequest;
use Chatom\Forum\Moderation\Internal\Http\Requests\RestorePostRequest;
use Chatom\Forum\Moderation\Internal\Http\Resources\ForumFlagResource;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Forum\Moderation\Internal\Persistence\ForumFlagReadRepository;
use Chatom\Forum\Moderation\Internal\Services\ForumModerationAuthorization;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Http\Concerns\ResolvesChatomHttp;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Http\Resources\MessageResource;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as HttpController;
use Packman\Attributes\Internal;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Thin HTTP entry for post-hoc forum moderation — community flags, moderator
 * hide/restore, and the flag queue. Every write goes through a forum operation (the only
 * transactional boundary) whose Authorize stage checks ForumModerationAuthorization
 * (membership for a flag; membership + the DeleteAnyMessage grant for a moderator
 * action) — a denied actor gets a 403 ActionNotAllowedException, a non-authenticated one
 * a 401 from the chatom.user middleware. No Eloquent calls live here: the message is
 * resolved through the space-aware MessageRepository, the channel through the channel
 * service, and the flag through the flag read repository.
 *
 * SCOPE: post-hoc moderation. The pre-publish PIPELINE (rate/content limits, approval-
 * first-N-posts, spam classifier) and the trust-band table are a DEFERRED 7b follow-up.
 */
#[Internal]
final class ForumModerationController extends HttpController
{
    use ResolvesChatomHttp, ResolvesForumSpace {
        ResolvesForumSpace::space insteadof ResolvesChatomHttp;
    }

    public function __construct(
        private readonly ForumTopicReadRepository $topics,
        private readonly ForumFlagReadRepository $flags,
        private readonly ForumOperations $operations,
        private readonly ForumModerationAuthorization $authorization,
        private readonly Messages $messageViews,
    ) {}

    /**
     * Flag (report) a post (write). Any active MEMBER of the topic channel may flag; a
     * non-member gets a 403, a non-authenticated request a 401. A member may flag a given
     * post ONCE — a repeat is an idempotent refresh, not an error. The operation verifies the
     * post belongs to a forum topic (else 422) and records the flag.
     */
    public function flag(FlagPostRequest $request, string $id): JsonResponse
    {
        $message = $this->resolveMessage($request, $id);
        $channel = $this->resolveChannel($request, $message->channel->value);

        $flagger = $this->actor($request);

        $flag = $this->operations->runFor(ForumFlag::class, ForumPlugin::FLAG_POST, $flagger, new FlagPostCommand(
            message: $message,
            channel: $channel,
            flagger: $flagger,
            reason: $request->reason(),
        ));

        return ForumFlagResource::make($flag)
            ->response()
            ->setStatusCode(HttpResponse::HTTP_CREATED);
    }

    /**
     * Hide a post (moderator write). Grant-gated: the actor must be a member WITH the
     * DeleteAnyMessage grant — a non-moderator gets a 403. The operation sets the status to
     * Hidden, records an audit row (prev->new) and resolves any open flags on the post.
     */
    public function hide(HidePostRequest $request, string $id): JsonResponse
    {
        $message = $this->resolveMessage($request, $id);
        $channel = $this->resolveChannel($request, $message->channel->value);

        $actor = $this->actor($request);

        $hidden = $this->operations->runFor(ModeratedPost::class, ForumPlugin::HIDE_POST, $actor, new HidePostCommand(
            message: $message,
            channel: $channel,
            actor: $actor,
            expectedRevision: $request->expectedRevision(),
            reasonCode: $request->reasonCode(),
            note: $request->note(),
        ))->message;

        return MessageResource::make($this->messageViews->find(new FindMessage(message: $hidden->id, space: SpaceId::from($this->space($request)), includeContributions: false)))->response();
    }

    /**
     * Restore a hidden post (moderator write). Grant-gated as hide. The operation reverts
     * the status to the value it held before the hide and records an audit row.
     */
    public function restore(RestorePostRequest $request, string $id): JsonResponse
    {
        $message = $this->resolveMessage($request, $id);
        $channel = $this->resolveChannel($request, $message->channel->value);

        $actor = $this->actor($request);

        $restored = $this->operations->runFor(ModeratedPost::class, ForumPlugin::RESTORE_POST, $actor, new RestorePostCommand(
            message: $message,
            channel: $channel,
            actor: $actor,
            expectedRevision: $request->expectedRevision(),
        ))->message;

        return MessageResource::make($this->messageViews->find(new FindMessage(message: $restored->id, space: SpaceId::from($this->space($request)), includeContributions: false)))->response();
    }

    /**
     * The open-flag queue for a topic (moderator read). Grant-gated: the actor must hold
     * the DeleteAnyMessage grant on the topic channel — a non-moderator gets a 403. Lists
     * the still-open flags on the topic's posts, cursor-paginated.
     */
    public function queue(Request $request, string $slug): JsonResponse
    {
        $topic = $this->resolveTopic($slug);
        $channel = $this->forumChannel($request, (string) $topic->channel_id, ChannelNotFoundException::forMessage("Unknown forum topic [{$slug}]."));

        $actor = $this->actor($request);

        $this->authorizeOrFail(
            $this->authorization->canModerate(channel: $channel, actor: $actor),
            exception: ActionNotAllowedException::class,
        );

        $flags = $this->flags->openQueue(
            channelId: $channel->id->value,
            viewer: resolve(ActorDirectory::class)->refOf($actor),
            cursor: $this->cursor($request, $this->listScope($request, 'forum-flags', $channel->id->value)),
            limit: $this->paginationLimit($request) ?? 50,
        );

        return ForumFlagResource::collection($flags)->response();
    }

    /**
     * Resolve a single open flag (moderator write). Grant-gated on the flagged post's
     * topic channel: the actor must hold DeleteAnyMessage — a non-moderator gets a 403.
     * The operation stamps the flag resolved and records an audit row; an already-resolved
     * flag is a 422.
     */
    public function resolve(ResolveFlagRequest $request, string $id): JsonResponse
    {
        $flag = $this->resolveFlagRow($id);
        // A flag of a post the caller cannot see answers like a missing flag, never naming its post or channel.
        $missing = MessageNotFoundException::forMessage("Unknown forum flag [{$id}].");

        try {
            $message = $this->forumMessage($request, StoredValue::string($flag->getAttribute('message_id')), moderation: true);
            $channel = $this->forumChannel($request, $message->channel->value, $missing);
        } catch (MessageNotFoundException) {
            throw $missing;
        }
        $actor = $this->actor($request);

        $this->operations->run(ForumPlugin::RESOLVE_FLAG, $actor, new ResolveFlagCommand(
            flag: $flag,
            channel: $channel,
            resolver: $actor,
        ));

        return new JsonResponse(status: HttpResponse::HTTP_NO_CONTENT);
    }

    /**
     * Resolve the route-bound message through the space-aware repository, 404 on absence. A pending or hidden post
     * resolves only for a moderator of its channel, who sees it in the topic's post list; anyone else gets the 404 of
     * a missing post.
     */
    private function resolveMessage(Request $request, string $id): MessageSnapshot
    {
        return $this->forumMessage($request, $id, moderation: true);
    }

    /**
     * Resolve the post's channel through the channel service (space-aware read), 404 on
     * absence — the channel carries the membership + grant matrix the gates read.
     */
    private function resolveChannel(Request $request, string $id): ChannelSnapshot
    {
        return $this->forumChannel($request, $id);
    }

    /**
     * Resolve the route-bound topic by slug through the read repository, 404 on absence.
     */
    private function resolveTopic(string $slug): ForumTopic
    {
        $topic = $this->topics->findBySlug($slug);

        if (! $topic instanceof ForumTopic) {
            throw ChannelNotFoundException::forMessage("Unknown forum topic [{$slug}].");
        }

        return $topic;
    }

    /**
     * Resolve the route-bound flag through the flag read repository, 404 on absence.
     */
    private function resolveFlagRow(string $id): ForumFlag
    {
        $flag = $this->flags->find($id);

        if (! $flag instanceof ForumFlag) {
            throw MessageNotFoundException::forMessage("Unknown forum flag [{$id}].");
        }

        return $flag;
    }
}
