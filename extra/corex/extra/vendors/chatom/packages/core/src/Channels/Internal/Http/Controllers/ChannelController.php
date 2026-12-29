<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Http\Controllers;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Internal\Policies\SpacePolicyResolver;
use Chatom\Channels\Data\ChannelView;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Data\QueryChannelsInput;
use Chatom\Channels\Internal\Http\Requests\ChannelRevisionRequest;
use Chatom\Channels\Internal\Http\Requests\CreateChannelRequest;
use Chatom\Channels\Internal\Http\Requests\UpdateChannelRequest;
use Chatom\Channels\Internal\Http\Resources\ChannelResource;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Internal\Views\ChannelViewMapper;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Http\Internal\Contract\PaginationQuery;
use Chatom\Http\Internal\Controllers\Controller;
use Chatom\Http\Internal\Requests\BodylessRequest;
use Chatom\Http\Resources\CursorResourceCollection;
use Chatom\Members\Internal\Http\Requests\AddMemberRequest;
use Chatom\Members\Internal\Http\Resources\MemberResource;
use Chatom\Members\Internal\Views\MemberViewMapper;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Support\Internal\Values;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\CursorPaginator;
use Packman\Attributes\Internal;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Thin HTTP entry for channels: reads go through ChannelService (and its
 * repository), writes through ChannelService, authorization through the space's
 * channel policy (SpacePolicyResolver), and every response is a Resource. No
 * Eloquent calls live here.
 */
#[Internal]
final class ChannelController extends Controller
{
    /**
     * The actor type a bare REST member id (`user_id`, `member_ids`, `{member}`) names — the shorthand of the default
     * type, the one the bundled user provider registers. A member of any other type is an ActorRef: `member` and
     * `members` in a body, `type:id` in the path.
     */
    private const string MEMBER_TYPE = 'user';

    public function __construct(
        private readonly PaginationLimits $pagination,
        private readonly ChannelService $channels,
        private readonly SpacePolicyResolver $policies,
        private readonly ChannelViewMapper $views,
        private readonly MemberViewMapper $memberViews,
        private readonly ScopeResolver $scopes,
        private readonly ActorDirectory $actors,
    ) {}

    /**
     * Cursor-paginated channels the configured policy lets the actor view (read).
     */
    public function index(Request $request): CursorResourceCollection
    {
        $space = $this->space($request);
        $channels = $this->channels->query(
            actor: $this->actor($request),
            criteria: new QueryChannelsInput(
                type: is_string($request->input('type')) ? $request->input('type') : null,
                space: $space,
                includeArchived: $request->boolean('include_archived'),
                cursor: $this->listingCursor($request, 'channels', [
                    'type' => is_string($request->input('type')) ? $request->input('type') : null,
                    'include_archived' => $request->boolean('include_archived'),
                ]),
                limit: $this->paginationLimit($request) ?? PaginationQuery::limitsForSpace($this->pagination, $this->scopes->space($space))->defaultLimit,
            ),
        );

        /** @var CursorPaginator<int, Channel> $channels */
        return CursorResourceCollection::project($channels, ChannelResource::class, array_map(fn (Channel $channel): ChannelView => $this->views->map($channel, $this->scopes->space($this->space($request))), $channels->items()));
    }

    /**
     * Create a channel with the actor as Owner (write).
     */
    public function store(CreateChannelRequest $request): JsonResponse
    {
        $channel = $this->channels->create(new CreateChannelInput(
            type: Values::string($request->validated('type')),
            createdBy: $this->actors->refOf($this->actor($request)),
            space: $this->space($request),
            name: is_string($request->validated('name')) ? $request->validated('name') : null,
            memberIds: $request->memberRefs(),
            extraData: $request->extraDataPayload(),
            settings: $request->settingsPayload(),
        ));

        return ChannelResource::make($this->views->map($channel, $this->scopes->space($this->space($request))))
            ->response()
            ->setStatusCode(HttpResponse::HTTP_CREATED);
    }

    /**
     * A single channel (read, view-authorized).
     */
    public function show(Request $request, string $channel): ChannelResource
    {
        $model = $this->resolveChannel($request, $channel);

        return ChannelResource::make($this->views->map($model, $this->scopes->space($this->space($request))));
    }

    /**
     * Apply a partial channel update (write, update-authorized).
     */
    public function update(UpdateChannelRequest $request, string $channel): ChannelResource
    {
        $model = $this->resolveChannel($request, $channel);

        $this->authorizeOrFail(
            $this->policies->forChannel($model)->update($this->actor($request), $model),
            exception: ActionNotAllowedException::class,
        );

        $updated = $this->channels->update(
            channel: $model,
            attributes: $request->channelAttributes(),
            actor: $this->actor($request),
            expectedRevision: $request->expectedRevision(),
        );

        return ChannelResource::make($this->views->map($updated, $this->scopes->space($this->space($request))));
    }

    /**
     * Soft-delete a channel (write, delete-authorized).
     */
    public function destroy(ChannelRevisionRequest $request, string $channel): Response
    {
        $model = $this->resolveChannel($request, $channel);

        $this->authorizeOrFail(
            $this->policies->forChannel($model)->delete($this->actor($request), $model),
            exception: ActionNotAllowedException::class,
        );

        $this->channels->delete($model, $this->actor($request), $request->expectedRevision());

        return response()->noContent();
    }

    /**
     * Add a member to a channel (write, addMember-authorized).
     */
    public function storeMember(AddMemberRequest $request, string $channel): JsonResponse
    {
        $model = $this->resolveChannel($request, $channel);
        $target = $this->actors->resolve($request->target());

        $this->authorizeOrFail(
            $this->policies->forChannel($model)->addMember(
                caller: $this->actor($request),
                channel: $model,
                target: $target,
                role: $request->role(),
            ),
            exception: ActionNotAllowedException::class,
        );

        $member = $this->channels->addMember(
            channel: $model,
            actor: $target,
            role: $request->role(),
            caller: $this->actor($request),
        );

        return MemberResource::make($this->memberViews->map($member))
            ->response()
            ->setStatusCode(HttpResponse::HTTP_CREATED);
    }

    /**
     * Remove a member from a channel (write, removeMember-authorized).
     */
    public function destroyMember(BodylessRequest $request, string $channel, string $member): Response
    {
        $model = $this->resolveChannel($request, $channel);
        $target = $this->member($member);

        $this->authorizeOrFail(
            $this->policies->forChannel($model)->removeMember(
                caller: $this->actor($request),
                channel: $model,
                target: $target,
            ),
            exception: ActionNotAllowedException::class,
        );

        $this->channels->removeMember(
            channel: $model,
            actor: $target,
            caller: $this->actor($request),
        );

        return response()->noContent();
    }

    /**
     * Archive a channel (write, delete-authorized).
     */
    public function archive(ChannelRevisionRequest $request, string $channel): ChannelResource
    {
        $model = $this->resolveChannel($request, $channel);

        $this->authorizeOrFail(
            $this->policies->forChannel($model)->delete($this->actor($request), $model),
            exception: ActionNotAllowedException::class,
        );

        return ChannelResource::make($this->views->map($this->channels->archive($model, $this->actor($request), $request->expectedRevision()), $this->scopes->space($this->space($request))));
    }

    /**
     * Unarchive a channel (write, delete-authorized).
     */
    public function unarchive(ChannelRevisionRequest $request, string $channel): ChannelResource
    {
        $model = $this->resolveChannel($request, $channel);

        $this->authorizeOrFail(
            $this->policies->forChannel($model)->delete($this->actor($request), $model),
            exception: ActionNotAllowedException::class,
        );

        return ChannelResource::make($this->views->map($this->channels->unarchive($model, $this->actor($request), $request->expectedRevision()), $this->scopes->space($this->space($request))));
    }

    /**
     * Resolve a REST member id through the configured actor providers, so the
     * services and policies see the provider's own actor. The channel passed in is
     * already visible to the caller (visibleChannelOrFail), so an unknown member id
     * (404) leaks nothing about a channel the caller cannot see.
     */
    private function member(string $member): Actor
    {
        return $this->actors->resolve(str_contains($member, ':') ? ActorRef::parse($member) : ActorRef::of(self::MEMBER_TYPE, $member));
    }

    /**
     * Resolve a route-bound channel through the service (space-aware read), 404 on
     * absence. The controller never queries Eloquent directly.
     */
    private function resolveChannel(Request $request, string $id): Channel
    {
        return $this->visibleChannelOrFail($request, $this->channels->find(id: $id, space: $this->space($request)), $id);
    }
}
