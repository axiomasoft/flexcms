<?php

declare(strict_types=1);

namespace Chatom\Mentions\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Http\Internal\Contract\PaginationQuery;
use Chatom\Members\Models\ChannelMember;
use Chatom\Mentions\Internal\Contracts\MentionRepository;
use Chatom\Mentions\Models\Mention;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Packman\Attributes\Internal;

/**
 * The mentions-inbox read: an actor's own mentions, newest first. A thin
 * read-only delegator over the MentionRepository — no persistence, no Request.
 * Scoping to the actor (actor_id = the actor's chatom id) is the authorization:
 * the inbox is the actor's own data, so there is no separate grant to check
 * beyond the caller having resolved the actor at all.
 */
#[Internal]
final readonly class MentionService
{
    public function __construct(
        private PaginationLimits $pagination,
        private MentionRepository $mentions,
        private SpaceRegistry $spaces,
    ) {}

    /**
     * Cursor-paginated mentions of the acting Actor, newest first, each with
     * its message eager-loaded. The limit is clamped to the configured maximum by
     * the repository.
     *
     * @param  Builder<ChannelMember>|list<string>|null  $channelIds  the channels the reader may view (see MentionRepository)
     * @return CursorPaginator<int, Mention>
     */
    public function forActor(
        Actor $actor,
        ?string $cursor = null,
        ?int $limit = null,
        ?string $space = null,
        Builder|array|null $channelIds = null,
    ): CursorPaginator {
        return $this->mentions->forUser(
            userId: resolve(ActorDirectory::class)->refOf($actor),
            cursor: $cursor,
            limit: $limit ?? PaginationQuery::limitsForSpace($this->pagination, $this->spaces->get($space ?? 'default'))->defaultLimit,
            space: $space,
            channelIds: $channelIds,
        );
    }
}
