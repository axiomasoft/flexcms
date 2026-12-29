<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Forum\ReadState\Internal\Http\Resources\ForumTopicViewerState;
use Chatom\Forum\ReadState\Internal\Persistence\ForumReadStateReadRepository;
use Chatom\Forum\Topics\Internal\Http\Resources\ForumPostAccepted;
use Chatom\Forum\Topics\Internal\Http\Resources\ForumTopicResource;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Votes\Internal\Http\Resources\ForumPostVote;
use Chatom\Forum\Votes\Internal\Persistence\ForumVoteReadRepository;
use Chatom\Http\Resources\CursorResourceCollection;
use Chatom\Messages\Contracts\MessageViewerProjection;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Http\Resources\MessageResource;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Data\Page;
use Illuminate\Http\Request;
use Illuminate\Pagination\CursorPaginator;
use Packman\Attributes\Internal;

/**
 * Assembles viewer-enriched forum topic and post HTTP projections:
 * - Feed read-state and withheld pointer enrichment for topic listings
 * - Single-topic withheld pointer masking
 * - Topic post viewer projection, vote stats/ballots, can_accept capability merging,
 *   and cursor-paginated posts envelope assembly
 */
#[Internal]
final readonly class ForumTopicViewAssembler
{
    public function __construct(
        private ForumTopicAuthorization $authorization,
        private MessageViewerProjection $viewerProjection,
        private ForumVoteReadRepository $votes,
        private ForumReadStateReadRepository $readState,
        private ForumTopicWithheldPointers $withheldPointers,
    ) {}

    /**
     * Enrich a paginated forum topic feed with batched per-viewer read-state indicators
     * and withheld pointer masking (no per-topic N+1).
     *
     * @param  CursorPaginator<int, ForumTopic>  $topics
     */
    public function enrichFeed(
        CursorPaginator $topics,
        Actor $viewer,
        ActorRef $memberId,
        string $space,
    ): CursorResourceCollection {
        // Per-viewer UNREAD indicator, BATCHED across the whole page: one query for the
        // viewer's watermarks and read cursors (WHERE member_id=? AND channel_id IN (...)),
        // one grouped query for each topic's latest post ordinal, one for the viewer's muted topics
        // — no per-topic N+1.
        $channelIds = array_map(
            static fn (ForumTopic $topic): string => (string) $topic->channel_id,
            array_values($topics->items()),
        );

        [$watermarks, $unreadCounts] = $this->readState->watermarksAndUnreadCountsFor(memberId: $memberId, channelIds: $channelIds);
        $latestPostNumbers = $this->readState->latestPostNumbersFor(channelIds: $channelIds);
        $mutedChannelIds = $this->readState->mutedTopicChannelIds(memberId: $memberId, channelIds: $channelIds);

        $masked = $this->withheldPointers->forViewer($topics->items(), $viewer, $space);

        $topics->through(
            static fn (ForumTopic $topic): ForumTopicResource => ForumTopicResource::make($topic)
                ->withMaskedMessages($masked[(string) $topic->channel_id] ?? [])
                ->withViewerState(ForumTopicViewerState::forTopic(
                    channelId: (string) $topic->channel_id,
                    watermarks: $watermarks,
                    latestPostNumbers: $latestPostNumbers,
                    mutedChannelIds: $mutedChannelIds,
                    unreadCounts: $unreadCounts,
                )),
        );

        return ForumTopicResource::collection($topics);
    }

    /**
     * Build a single topic resource with withheld first/accepted pointers masked for the viewer.
     *
     * @param  list<string>  $knownVisibleIds
     */
    public function topicResource(ForumTopic $topic, Actor $viewer, string $space, array $knownVisibleIds = []): ForumTopicResource
    {
        return ForumTopicResource::make($topic)
            ->withMaskedMessages($this->withheldPointers->forViewer([$topic], $viewer, $space, $knownVisibleIds)[(string) $topic->channel_id] ?? []);
    }

    /**
     * Assemble the nested cursor-paginated posts envelope for a topic view, combining
     * core viewer projections, forum vote tallies/ballots, accepted-answer flags, and
     * topic-level can_accept capabilities in batched queries.
     *
     * @param  Page<MessageView>  $posts
     * @return array{
     *     data: array<mixed>,
     *     links: array{first: null, last: null, prev: null, next: string|null},
     *     meta: array{path: string, per_page: int, cursor: string|null, next_cursor: string|null, prev_cursor: null}
     * }
     */
    public function assemblePostsEnvelope(
        Request $request,
        ForumTopic $topic,
        ChannelSnapshot $channel,
        Page $posts,
        Actor $actor,
        ActorRef $actorRef,
        SpaceId $spaceId,
        int $perPage,
    ): array {
        $views = $posts->items;
        $snapshots = array_map(
            static fn (MessageView $view): MessageSnapshot => new MessageSnapshot(
                id: $view->id,
                channel: $view->channel,
                sender: $view->sender,
                type: $view->type,
                status: $view->status,
                content: $view->content,
                body: $view->body,
                silent: $view->silent,
                parent: $view->parent,
                threadRoot: $view->threadRoot,
                replyTo: $view->replyTo,
                position: $view->position,
                revision: $view->revision,
                createdAt: $view->createdAt,
                updatedAt: $view->updatedAt,
                editedAt: $view->editedAt,
            ),
            $views,
        );
        $viewerState = $this->viewerProjection->forPage($spaceId, $actorRef, $snapshots, $channel->id);

        // can_accept is a FORUM concern (core's ViewerProjection knows nothing about
        // AcceptAnswer), computed ONCE per request through the SAME evaluator the
        // accept endpoint enforces (ForumTopicAuthorization::canAcceptAnswer) — never
        // reimplemented inline, never per-post (uniform across the whole page, since
        // every post on this page belongs to this topic's own channel).
        $canAccept = $this->authorization->canAcceptAnswer(channel: $channel, actor: $actor);

        // Forum votes are NOT a core extension, so they do NOT flow through
        // ViewerProjection. Add the forum vote alongside it, BATCHED: one query for the
        // viewer's own votes across the page and one for the shared aggregates (no
        // N+1). The per-viewer myVote is merged under viewer_state.vote (correct per
        // distinct viewer); the shared score/up/down rides on the post resource.
        $messageIds = array_map(static fn (MessageView $view): string => $view->id->value, $views);

        $ownVotes = $this->votes->ownVotesForViewer(
            messageIds: $messageIds,
            memberId: $actorRef,
        );

        $voteStats = $this->votes->statsForMessages(messageIds: $messageIds);

        // The topic's single accepted-answer pointer, read once from the already-loaded
        // topic (no extra query) — each post is flagged is_accepted against it below.
        $acceptedMessageId = $topic->accepted_message_id !== null
            ? (string) $topic->accepted_message_id
            : null;

        $postsResources = array_map(
            fn (MessageView $message): MessageResource => MessageResource::make($message)
                ->withViewerState($this->mergeCanAccept(
                    state: $this->mergeVoteState(
                        state: $viewerState[$message->id->value]->data ?? [],
                        messageId: $message->id->value,
                        ownVotes: $ownVotes,
                    ),
                    canAccept: $canAccept,
                ))
                ->withSpaceExtras([
                    ...ForumPostVote::extra(
                        messageId: $message->id->value,
                        voteStats: $voteStats,
                    ),
                    ...ForumPostAccepted::extra(
                        messageId: $message->id->value,
                        acceptedMessageId: $acceptedMessageId,
                    ),
                ]),
            $views,
        );

        return [
            'data' => MessageResource::collection($postsResources)->resolve($request),
            'links' => [
                'first' => null,
                'last' => null,
                'prev' => null,
                'next' => $posts->nextCursor === null ? null : $request->fullUrlWithQuery(['cursor' => $posts->nextCursor]),
            ],
            'meta' => [
                'path' => $request->url(),
                'per_page' => $perPage,
                'cursor' => $posts->nextCursor,
                'next_cursor' => $posts->nextCursor,
                'prev_cursor' => null,
            ],
        ];
    }

    /**
     * Merge the VIEWER-SPECIFIC forum vote into the message's viewer_state alongside
     * the core own_reactions + extension state: viewer_state.vote = { myVote } — the
     * per-viewer optimistic-UI truth. Attached ONLY when the viewer has actually voted,
     * so a non-voter contributes no vote state and viewer_state stays sparse/null (the
     * projection contract — a viewer with no state gets a null viewer_state). The
     * SHARED score/up/down rides on the post resource (ForumPostVote::extra), NEVER
     * here, so a cached shared resource never carries one viewer's ballot.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, int>  $ownVotes
     * @return array<string, mixed>
     */
    private function mergeVoteState(array $state, string $messageId, array $ownVotes): array
    {
        $myVote = $ownVotes[$messageId] ?? 0;

        if ($myVote !== 0) {
            $state['vote'] = ['myVote' => $myVote];
        }

        return $state;
    }

    /**
     * Merge the topic-level can_accept capability into a post's viewer_state,
     * mirroring core's can_edit/can_delete: explicit-when-member, absent otherwise.
     * The capabilities block only exists when the viewer IS a member (core populated
     * can_edit/can_delete for it); when the viewer is not a member there is no
     * capabilities key at all, and we must NOT fabricate one just for can_accept —
     * viewer_state stays sparse (canAcceptAnswer is false for a non-member anyway, so
     * this never contradicts the invariant). can_accept is UNIFORM across the whole
     * page — a single canAcceptAnswer() evaluation reused for every post, never a
     * per-post authorization query.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function mergeCanAccept(array $state, bool $canAccept): array
    {
        if (! isset($state['capabilities']) || ! is_array($state['capabilities'])) {
            return $state;
        }

        $state['capabilities']['can_accept'] = $canAccept;

        return $state;
    }
}
