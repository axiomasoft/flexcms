<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Http\Controllers;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Forum\Data\ForumFeedQuery;
use Chatom\Forum\Data\ForumTopicQuery;
use Chatom\Forum\Enums\ForumFeedOrder;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Http\Concerns\ResolvesForumSpace;
use Chatom\Forum\Internal\Services\ForumOperations;
use Chatom\Forum\Moderation\Internal\Persistence\ForumPostReadRepository;
use Chatom\Forum\Topics\Internal\Data\AcceptAnswerCommand;
use Chatom\Forum\Topics\Internal\Data\CreateTopicCommand;
use Chatom\Forum\Topics\Internal\Http\Requests\AcceptAnswerRequest;
use Chatom\Forum\Topics\Internal\Http\Requests\CreateTopicRequest;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Forum\Topics\Internal\Services\ForumTopicReads;
use Chatom\Forum\Topics\Internal\Services\ForumTopicViewAssembler;
use Chatom\Http\Concerns\ResolvesChatomHttp;
use Chatom\Messages\Data\MessageView;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Data\Page;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as HttpController;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Thin HTTP entry for forum topics. Writes go through the forum.create-topic and
 * forum.accept-answer operations, each its own transactional boundary — reads through the
 * ForumTopicReadRepository and core's MessageService (the existing cursor-paginated
 * history). Authorization flows through the forum_topic grant matrix
 * (ForumTopicAuthorization); reads respect channel visibility via the space channel
 * policy. No Eloquent calls live here.
 */
#[Internal]
final class ForumTopicController extends HttpController
{
    use ResolvesChatomHttp, ResolvesForumSpace {
        ResolvesForumSpace::space insteadof ResolvesChatomHttp;
    }

    public function __construct(
        private readonly ForumOperations $operations,
        private readonly ForumTopicReadRepository $topics,
        private readonly ForumPostReadRepository $posts,
        private readonly ForumTopicReads $reads,
        private readonly ForumTopicViewAssembler $views,
        private readonly ActorDirectory $actors,
        private readonly PaginationLimits $pagination,
    ) {}

    /**
     * The filtered, sorted topic list (read). Optional ?sort=hot|top|latest|new picks
     * the feed order (absent/unknown keeps the default, newest-first); optional
     * ?category=<slug>&tag=<slug> narrow WHICH topics appear — never their VISIBILITY:
     * category-first security keeps visibility on the category ACL, and a tag never
     * gates who may SEE a topic. Sort composes with the filters. An unknown filter slug
     * yields an empty page (no match), not a 404.
     */
    public function index(Request $request): JsonResponse
    {
        $space = $this->space($request);
        $viewer = $this->actor($request);
        $memberId = $this->actors->refOf($viewer);

        try {
            ['page' => $topics, 'scope' => $scope] = $this->reads->feedRows(new ForumFeedQuery(
                SpaceId::from($space),
                $memberId,
                $this->optionalString($request, 'category'),
                $this->optionalString($request, 'tag'),
                ForumFeedOrder::tryFrom($this->optionalString($request, 'sort') ?? '') ?? ForumFeedOrder::New,
                $this->inputCursor($request),
                min(100, $this->pagination->clamp($this->paginationLimit($request) ?? 20)),
            ));
        } catch (InvalidArgumentException $error) {
            throw ValidationException::withMessages(['query' => [$error->getMessage()]]);
        }

        $request->attributes->set('chatom_cursor_scope', $scope);

        return $this->views->enrichFeed($topics, $viewer, $memberId, $space)->response();
    }

    /**
     * Open a topic (write) through the forum.create-topic operation. The forum_topic
     * CreateTopic grant for the configured creator role gates it — an unauthorized
     * actor gets 403, no ad-hoc role check, and nothing is written. The operation
     * atomically creates the channel, the topic row and the first post; an
     * X-Idempotency-Key header makes a retry replay the topic the first call opened.
     */
    public function store(CreateTopicRequest $request): JsonResponse
    {
        $author = $this->actor($request);

        $topic = $this->operations->runFor(ForumTopic::class, ForumPlugin::CREATE_TOPIC, $author, new CreateTopicCommand(
            title: $request->title(),
            author: $author,
            body: $request->body(),
            content: $request->contentDocument(),
            forumMode: $request->forumMode(),
            categorySlug: $request->categorySlug(),
            tagSlugs: $request->tagSlugs(),
            clientKey: $request->idempotencyKey(),
        ));

        return $this->views->topicResource($topic, $author, $this->space($request))
            ->response()
            ->setStatusCode(HttpResponse::HTTP_CREATED);
    }

    /**
     * Accept a post as the topic's answer (write) through the forum.accept-answer
     * operation. Authorization goes through the member+grant path
     * (ForumTopicAuthorization::canAcceptAnswer): the acting member must be a member of
     * the topic channel WITH the AcceptAnswer grant — a non-member or a member lacking
     * it gets a 403, no ad-hoc role check. The operation resolves the post (404), verifies
     * it belongs to the topic's channel (else 422) and moves the single accepted-answer
     * pointer, stamping who/when and flagging needs_rerank. Idempotent: re-accepting the
     * same post re-stamps, accepting another switches the pointer.
     */
    public function accept(AcceptAnswerRequest $request, string $slug): JsonResponse
    {
        $topic = $this->resolveTopic($slug);
        $channel = $this->forumChannel($request, (string) $topic->channel_id, ChannelNotFoundException::forMessage("Unknown forum topic [{$slug}]."));

        $actor = $this->actor($request);

        $accepted = $this->operations->runFor(ForumTopic::class, ForumPlugin::ACCEPT_ANSWER, $actor, new AcceptAnswerCommand(
            topic: $topic,
            channel: $channel,
            messageId: $request->messageId(),
            acceptor: $actor,
        ));

        return $this->views->topicResource($accepted, $actor, $this->space($request))->response();
    }

    /**
     * A topic by slug plus its flat post list (read, view-authorized). The post
     * list reuses core's cursor-paginated channel history; visibility is enforced
     * through the space channel policy on the topic's channel.
     */
    public function show(Request $request, string $slug): JsonResponse
    {
        $space = $this->space($request);
        $spaceId = SpaceId::from($space);
        $actor = $this->actor($request);
        $actorRef = $this->actors->refOf($actor);

        try {
            $topic = $this->reads->visibleTopic(new ForumTopicQuery($spaceId, $actorRef, $slug));
        } catch (InvalidArgumentException $error) {
            throw ValidationException::withMessages(['slug' => [$error->getMessage()]]);
        }

        if (! $topic instanceof ForumTopic) {
            throw ChannelNotFoundException::forMessage("Unknown forum topic [{$slug}].");
        }

        $channel = $this->forumChannel($request, (string) $topic->channel_id, ChannelNotFoundException::forMessage("Unknown forum topic [{$slug}]."));
        $perPage = $this->paginationLimit($request) ?? 50;

        // A moderator (DeleteAnyMessage on the topic channel) sees hidden posts (flagged
        // for review); a non-moderator's page excludes them. This is a ROW filter over the
        // SAME cursor key core uses (created_at + id), so paging stays stable per viewer —
        // a hidden post simply drops out, the cursor never shifts.
        $posts = $this->resolvePosts($request, $channel, $actorRef, $space, $perPage);
        $postsEnvelope = $this->views->assemblePostsEnvelope(
            request: $request,
            topic: $topic,
            channel: $channel,
            posts: $posts,
            actor: $actor,
            actorRef: $actorRef,
            spaceId: $spaceId,
            perPage: $perPage,
        );

        $knownVisibleIds = array_map(static fn (MessageView $view): string => $view->id->value, $posts->items);

        return $this->views->topicResource($topic, $actor, $space, knownVisibleIds: $knownVisibleIds)
            ->additional(['posts' => $postsEnvelope])
            ->response();
    }

    /**
     * Resolve a route-bound topic by slug through the read repository, 404 on
     * absence. The controller never queries Eloquent directly.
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
     * Resolve the topic's post page (read): flat sequence order via the forum's post
     * history, narrowed to the posts $visibility shows (withheld posts only for a
     * moderator). The cursor KEY is unchanged from core (created_at + id), so hiding a
     * post filters ROWS without shifting the paging key.
     *
     * Vote-quality ordering (?sort=best/hot/top) is deferred to the forum RANKING slice:
     * a joined, nullable aggregate (wilson) cannot be cursor-paged safely across
     * PostgreSQL/MySQL/SQLite (a SELECT alias is not visible in the cursor WHERE; a
     * nullable order key is unstable), so best-sort needs a MATERIALIZED,
     * cursor-addressable rank column it does not have yet.
     *
     * @return Page<MessageView>
     */
    private function resolvePosts(Request $request, ChannelSnapshot $channel, ActorRef $viewer, string $space, int $limit): Page
    {
        return $this->posts->history(
            channelId: $channel->id->value,
            viewer: $viewer,
            cursor: $this->inputCursor($request),
            limit: $limit,
            space: $space,
        );
    }

    private function optionalString(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function inputCursor(Request $request): ?string
    {
        $value = $request->query('cursor');

        if ($value !== null && ! is_string($value)) {
            throw ValidationException::withMessages(['cursor' => ['The cursor must be a string.']]);
        }

        return $value;
    }
}
