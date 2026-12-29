<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Reads;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Contracts\ChannelListingScope;
use Chatom\Channels\Data\ChannelReference;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Http\Internal\Contract\HistoryCursor;
use Chatom\Messages\Contracts\MessageListingScope;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageReference;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Data\ViewerMessageHistory;
use Chatom\Messages\Enums\MessageHistoryOrder;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Messages\Internal\Persistence\MessageHides;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\Persistence\SpaceBoundModel;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Data\Page;
use Chatom\Support\Internal\KeyShape;
use Chatom\Support\Internal\Values;
use Closure;
use Illuminate\Pagination\Cursor;
use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Internal;

#[Internal]
final readonly class SqlViewerMessages implements ViewerMessageReader
{
    private const int HISTORY_WINDOW_FACTOR = 4;

    public function __construct(
        private ReadStorage $storage, private ChannelAccess $access, private Authorizer $authorization,
        private ChannelListingScope $channels, private MessageListingScope $visibility, private PaginationLimits $limits,
        private MessageViewMapper $views, private ScopeResolver $scopes, private MessageHides $hides,
        private SpaceRegistry $spaceRegistry,
    ) {}

    public function history(ViewerMessageHistory $query): Page
    {
        if ($query->limit > min(100, $this->limits->maxLimit)) {
            throw new InvalidArgumentException('History exceeds the configured page limit.');
        }

        if (! $this->access->view($query->space, $query->channel, $query->viewer)) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$query->channel->value}].");
        }
        $space = $this->storage->spaces->get($query->space);
        $scope = implode(':', ['viewer-message-history', $this->scopes->tenantSegment(),
            hash('sha256', $space->storageFingerprint()), $query->space->value,
            (string) $query->viewer, $query->channel->value, $query->order->value]);
        $cursor = HistoryCursor::unwrap($query->cursor, $scope);
        $model = $this->messageModel($query->space);
        $this->storage->transactions->assertSame($query->space, $model);
        $rows = $model->newQuery()->where('channel_id', KeyShape::bind($space->idStrategyKey(), $query->channel->value))->whereNull('deleted_at');
        $this->hides->constrain($rows, $query->space, $query->viewer, $model->getTable().'.id');

        if (! $this->authorization->can($query->viewer, ChannelAction::DeleteAnyMessage, $query->channel, $query->space)) {
            $rows->whereIn('status', SqlMessageListing::streamStatuses());
        }
        $order = $query->order === MessageHistoryOrder::CreatedAtDescending ? 'created_at' : 'position';
        $rows->orderByDesc($order)->orderByDesc('id');
        // A null cursor lets Laravel resolve an unrelated cursor from the host request.
        $decoded = $order === 'position' && $cursor !== null ? Cursor::fromEncoded($cursor) : null;
        if ($decoded instanceof Cursor) {
            $position = Values::integer($decoded->parameter('position'));
            $forward = $decoded->pointsToNextItems();
            $rows->where('position', $forward ? '<=' : '>=', $position);
            $span = ($query->limit + 1) * self::HISTORY_WINDOW_FACTOR;
            $edge = $forward ? $position - $span : $position + $span;
            $page = (clone $rows)
                ->where('position', $forward ? '>' : '<', $edge)
                ->cursorPaginate($query->limit, cursor: $decoded);
            $exhausted = $forward ? ! $page->hasMorePages() : $page->onFirstPage();
            if ($exhausted && (! $forward || $edge >= 1)) {
                $page = $rows->cursorPaginate($query->limit, cursor: $decoded);
            }
        } else {
            $page = $rows->cursorPaginate($query->limit, cursor: $cursor ?? '');
        }
        $views = $this->views->mapMany($page->items(), $space);
        $items = [];
        foreach ($page->items() as $row) {
            $id = Values::string($row->getKey());

            if (isset($views[$id])) {
                $items[] = $views[$id];
            }
        }
        $next = $page->nextCursor()?->encode();

        return new Page($items, $next === null ? null : HistoryCursor::wrap($scope, $next));
    }

    public function visibilityOf(SpaceId $space, ActorRef $viewer, array $references): array
    {
        ReadInputs::bounded($references, MessageReferenceId::class, 200);

        if ($references === []) {
            return [];
        }
        $result = [];
        foreach ($references as $reference) {
            $result[$reference->message->value] = MessageReadVisibility::Missing;
        }

        $filter = $this->storage->referenceFilter($space, $references, 'requested_message');
        if (! $filter instanceof Closure) {
            return $result;
        }

        $rows = $this->storage->query($space, 'messages', 'requested_message')->where($filter);
        $this->channels->constrain($rows, $space, $viewer, new ChannelReference('requested_message'));
        $visible = $this->storage->query($space, 'messages', 'visible_message')->selectRaw('1')
            ->whereColumn('visible_message.id', 'requested_message.id');
        $this->visibility->constrain($visible, $space, $viewer, new MessageReference('visible_message', 'id', 'channel_id'));
        $found = $rows->select(['requested_message.id', 'requested_message.deleted_at'])
            ->selectSub($visible, 'chatom_is_visible')
            ->get();
        foreach ($found as $row) {
            $result[Values::string($row->id)] = $row->deleted_at !== null ? MessageReadVisibility::Deleted
                : ((bool) $row->chatom_is_visible ? MessageReadVisibility::Visible : MessageReadVisibility::Withheld);
        }

        return $result;
    }

    private function messageModel(SpaceId $space): Message
    {
        $model = SpaceBoundModel::make($this->spaceRegistry, $this->storage->transactions, $space->value, 'message');

        if (! $model instanceof Message) {
            throw new LogicException('The message model binding is invalid.');
        }

        return $model;
    }
}
