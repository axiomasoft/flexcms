<?php

declare(strict_types=1);

namespace Chatom\Search\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\ChatManager;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Http\Internal\Contract\PaginationQuery;
use Chatom\Messages\Data\SearchQuery;
use Chatom\Messages\Data\SearchResult;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule as MessageVisibility;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\KeyShape;
use Packman\Attributes\Internal;

/**
 * Channel-scoped message search, a thin read-only evaluator over the configured SearchDriver. The driver answers
 * with ids of the channel's space (the swap seam: the default DatabaseSearchDriver scans the messages table, an
 * external engine its own index); this service reads those ids back in the same space and keeps only what the viewer
 * is shown in the channel (MessageVisibility::forViewer, so a moderator also finds withheld messages and nobody finds
 * a deleted one), whatever an index still holds. No persistence and no Request here; the limit is clamped to the
 * configured maximum like the other read endpoints, and an empty query yields an empty result.
 */
#[Internal]
final readonly class SearchService
{
    /** How many times the configured maximum of ids one search may examine, refilling a page short of withheld hits. */
    private const int REFILL_FACTOR = 8;

    public function __construct(
        private ChatManager $manager,
        private SpaceDefinitions $spaces,
        private PaginationLimits $pagination,
    ) {}

    /**
     * The ids of the messages of $channel that match $text and that $viewer is shown, best first, at most the
     * clamped limit. The driver ranks before visibility is known, so while withheld or foreign ids leave the page
     * short the driver is asked for the missing remainder after its cursor. One search examines at most
     * REFILL_FACTOR times the configured maximum of ids: past it the page is shorter than the limit and nextCursor
     * continues after the ids examined; nextCursor is null when the driver has no more.
     */
    public function search(Channel $channel, Actor $viewer, string $text, ?int $limit = null, ?string $cursor = null): SearchResult
    {
        $space = $this->spaces->get(SpaceId::from($channel->chatomSpaceId()));
        $pagination = PaginationQuery::limitsForSpace($this->pagination, $space);
        $limit = $pagination->clamp($limit);
        if ($limit < 1 || trim($text) === '') {
            return new SearchResult([]);
        }

        $driver = $this->manager->searchDriver($space->driverOverride('search'));
        $visibility = MessageVisibility::forViewer($viewer, $channel);
        $ceiling = $pagination->maxLimit * self::REFILL_FACTOR;
        /** @var int|string $key Persisted channel primary key. */
        $key = $channel->getKey();
        $channelId = (string) $key;

        return RankedSearchPage::read(
            $driver,
            new SearchQuery($space->spaceId(), $channelId, $text, $limit, $cursor),
            $ceiling,
            fn (array $ids): array => $this->shown($space, $channelId, $visibility, $ids),
        );
    }

    /**
     * The ids that are messages of the channel in the space and are shown, in the order given. An id the space does
     * not hold — another space's, a stale index entry — is dropped, so a hit reveals nothing of what it is not.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function shown(Space $space, string $channelId, MessageVisibility $visibility, array $ids): array
    {
        /** @var class-string<Message> $class */
        $class = $space->model('message');
        $model = new $class;
        $model->setTable($space->table('messages'));
        resolve(SpaceTransactions::class)->assertSame($space->spaceId(), $model);
        $ids = array_values(array_filter($ids, $model->acceptsChatomKey(...)));

        if ($ids === []) {
            return [];
        }
        $bound = array_map(fn (string $id): string|int => KeyShape::bind($space->idStrategyKey(), $id), $ids);
        $query = $model->newQuery()->whereIn($model->getKeyName(), $bound)->where('channel_id', KeyShape::bind($space->idStrategyKey(), $channelId));
        $visibility->constrain($query);
        $present = [];

        /** @var int|string $key */
        foreach ($query->pluck($model->getKeyName()) as $key) {
            $present[(string) $key] = true;
        }

        return array_values(array_filter($ids, static fn (string $id): bool => isset($present[$id])));
    }
}
