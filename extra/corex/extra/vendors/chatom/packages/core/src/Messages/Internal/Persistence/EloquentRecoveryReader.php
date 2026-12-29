<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Persistence;

use BackedEnum;
use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Actors\Exceptions\UnknownActorTypeException;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Documents\Data\ResolvedExtension;
use Chatom\Http\Internal\Contract\PaginationQuery;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Internal\Contracts\RecoveryReader;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule as MessageVisibility;
use Chatom\Messages\Internal\Reads\ViewerStateProjector;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Messages\Models\Message;
use Chatom\Pins\Models\Pin;
use Chatom\Reactions\Models\Reaction;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\KeyShape;
use Chatom\Support\Internal\Values;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use LogicException;
use Packman\Attributes\Internal;

/**
 * @phpstan-import-type RecoveryRead from RecoveryReader
 *
 * Authoritative current projection for one channel. Soft-deleted messages stay
 * as tombstones without body. Hidden moderation rows omit content. The history
 * continuation is the oldest included position, not a read mark or checkpoint.
 */
#[Internal]
final readonly class EloquentRecoveryReader implements RecoveryReader
{
    public function __construct(
        private SpaceTransactions $transactions, private SpaceRegistry $spaces, private PaginationLimits $pagination,
        private ActorDirectory $actors, private MessageViewMapper $views, private ViewerStateProjector $viewerState,
        private MessageHides $hides) {}

    public function read(string $spaceId, string $channelId, ActorRef $actorId, int $messageLimit, ?Actor $viewer = null): array
    {
        if (! $this->spaces->has($spaceId)) {
            return $this->emptyRead($spaceId);
        }

        $space = $this->spaces->get($spaceId);

        return $this->transactions->run($space->spaceId(),
            fn (): array => $this->readSpace($space, $channelId, $actorId, $messageLimit, $viewer),
        );
    }

    /** @return RecoveryRead */
    private function readSpace(Space $space, string $channelId, ActorRef $actorId, int $messageLimit, ?Actor $viewer): array
    {
        $spaceId = $space->getId();
        $channelId = (string) KeyShape::bind($space->idStrategyKey(), $channelId);
        $boundChannel = KeyShape::bind($space->idStrategyKey(), $channelId);
        $empty = $this->emptyRead($spaceId);
        $channelModel = $this->model($space, 'channel', 'channels');
        $memberModel = $this->model($space, 'member', 'members');
        $messageModel = $this->model($space, 'message', 'messages');

        if (! $channelModel instanceof Channel || ! $memberModel instanceof ChannelMember
            || ! $messageModel instanceof Message
            || ! is_a($space->model('reaction'), Reaction::class, true)
            || ! is_a($space->model('pin'), Pin::class, true)) {
            throw new LogicException("Invalid recovery model map for space [{$spaceId}].");
        }

        $connection = $this->transactions->connection($space->spaceId());
        $channelRow = $connection->table($space->table('channels'))->where('id', $boundChannel)->first();

        /** @var Channel|null $channel */
        $channel = $channelRow === null ? null : $channelModel->newFromBuilder(Values::record((array) $channelRow), $space->connectionName());

        if ($channel === null || $channel->trashed()) {
            return $empty;
        }

        $members = $space->featureEnabled('members')
            ? $connection->table($space->table('members'))->where('channel_id', $boundChannel)->get()->map(
                fn (object $row): ChannelMember => $memberModel->newFromBuilder(Values::record((array) $row), $space->connectionName()),
            )
            : new Collection;
        $actor = $members->first(
            fn (ChannelMember $member): bool => ActorRef::of(Values::string($member->actor_type), Values::string($member->actor_id))->equals($actorId) && $member->left_at === null,
        );

        if ($actor === null) {
            $empty['found'] = true;

            return $empty;
        }

        $limit = max(1, min($messageLimit, PaginationQuery::limitsForSpace($this->pagination, $space)->maxLimit));
        $messages = $connection->table($space->table('messages'))
            ->where('channel_id', $boundChannel)
            ->orderByDesc('position')
            ->limit($limit + 1)
            ->get()->map(
                fn (object $row): Message => $messageModel->newFromBuilder(Values::record((array) $row), $space->connectionName()),
            );

        $continuation = null;

        if ($messages->count() > $limit) {
            $oldest = $messages->pop();
            $continuation = $oldest !== null ? (string) $oldest->position : null;
        }

        $visibleIds = [];
        $projectedMessages = [];
        $high = 0;
        $hidden = $messages->isEmpty()
            ? []
            : $connection->table($space->table('message_hides'))
                ->whereIn('message_id', $messages->map(fn (Message $message): string|int => KeyShape::bind($space->idStrategyKey(), Values::string($message->getKey())))->all())
                ->where('actor_type', $actorId->type)->where('actor_id', $actorId->id)->pluck('message_id')->mapWithKeys(fn ($id): array => [Values::string($id) => true])->all();
        $visibleMessages = [];

        foreach ($messages as $message) {
            $high = max($high, $message->position);
            $row = $this->messageRow($message, isset($hidden[Values::string($message->getKey())]));
            $projectedMessages[] = $row;

            if ($row['visible'] === true) {
                $visibleIds[] = Values::string($message->getKey());
                $visibleMessages[] = $message;
            }
        }
        $reactions = $visibleIds === [] || ! $space->featureEnabled('reactions')
            ? []
            : $connection->table($space->table('reactions'))->whereIn('message_id', array_map(fn (string $id): string|int => KeyShape::bind($space->idStrategyKey(), $id), $visibleIds))->get()->map(
                fn (object $row): array => [
                    'id' => Values::string($row->id),
                    'message_id' => Values::string($row->message_id),
                    'reactor' => ['type' => Values::string($row->actor_type), 'id' => Values::string($row->actor_id)],
                    'emoji' => Values::string($row->emoji),
                ],
            )->values()->all();

        $ownReactions = [];
        foreach ($reactions as $reaction) {
            if ($reaction['reactor']['type'] === $actorId->type && $reaction['reactor']['id'] === $actorId->id) {
                $ownReactions[$reaction['message_id']][] = $reaction['emoji'];
            }
        }
        $documents = $this->views->canonicalDocuments($visibleMessages);
        $views = $this->views->mapMany($visibleMessages, $space, documents: $documents);
        $viewerState = $viewer instanceof Actor ? $this->viewerState->forPage(
            messages: $visibleMessages,
            viewer: $viewer,
            space: $spaceId,
            channelId: $channelId,
            ownReactions: $ownReactions,
            channel: $channel,
            member: $actor,
            documents: $documents,
        ) : [];
        foreach ($projectedMessages as &$row) {
            $id = Values::string($row['id']);
            $view = $views[$id] ?? null;
            $row['nodes'] = $view === null ? [] : array_map(static fn (ResolvedExtension $node): array => $node->toArray(), $view->nodes);
            $row['viewer_state'] = $viewerState[$id] ?? null;

            if ($view !== null) {
                $row['content'] = $view->content->toArray();
                $row['body'] = $view->body;
                $row['reaction_summary'] = $view->reactionSummary;

                if ($view->attachments !== null) {
                    $row['attachments'] = array_map(static fn ($file): array => $file->toArray(), $view->attachments);
                }
            }
        }
        unset($row);

        $shown = $connection->table($space->table('messages'))->select($messageModel->getKeyName())->where('channel_id', $boundChannel);
        MessageVisibility::stream()->constrain($shown);
        $this->hides->constrain($shown, $space->spaceId(), $actorId, $space->table('messages').'.id');
        $pins = $space->featureEnabled('pins')
            ? $connection->table($space->table('pins'))->where('channel_id', $boundChannel)
                // A pin of a deleted, pending or hidden message is absent, as from the channel's pins list.
                ->whereIn('message_id', $shown)
                ->get()->map(
                    fn (object $row): array => [
                        'id' => Values::string($row->id),
                        'message_id' => Values::string($row->message_id),
                    ],
                )->values()->all()
            : [];

        $nodes = [];

        foreach ($projectedMessages as $row) {
            if ($row['visible'] !== true || ! is_array($row['content'])) {
                continue;
            }

            $nodes[] = [
                'message_id' => $row['id'],
                'revision' => $row['revision'],
                'content' => $row['content'],
            ];
        }

        $active = [];
        $removed = [];

        foreach ($members as $member) {
            if ($member->left_at !== null) {
                $removed[] = ['type' => Values::string($member->actor_type), 'id' => Values::string($member->actor_id)];

                continue;
            }

            $role = $member->getAttribute('channel_role');

            $active[] = [
                'channel_id' => $channelId,
                'member' => ['type' => Values::string($member->actor_type), 'id' => Values::string($member->actor_id)],
                'role' => $role instanceof MemberRole ? $role->value : Values::string($role),
                'revision' => $member->revision,
                'notifications' => $member->notifications,
                'joined_at' => $member->joined_at->toIso8601String(),
                'left_at' => null,
                'muted_until' => $member->muted_until?->toIso8601String(),
                'last_read_at' => $member->last_read_at?->toIso8601String(),
                'last_read_message_id' => $member->last_read_message_id !== null ? Values::string($member->last_read_message_id) : null,
            ];
        }

        return [
            'found' => true,
            'space' => $spaceId,
            'active_member' => true,
            'channel' => [
                'id' => Values::string($channel->getKey()),
                'type' => $channel->type,
                'name' => $channel->name,
                'revision' => $channel->revision,
                'frozen' => $channel->frozen,
                'member_count' => $channel->member_count,
                'settings' => $channel->settings,
                'extra_data' => $channel->getAttribute('extra_data'),
                'last_message_at' => $channel->last_message_at?->toIso8601String(),
                'archived_at' => $channel->archived_at?->toIso8601String(),
                'created_at' => $this->timestamp($channel, 'created_at'),
                'updated_at' => $this->timestamp($channel, 'updated_at'),
            ],
            'members' => $active,
            'removed_members' => $removed,
            'messages' => $projectedMessages,
            'history_continuation' => $continuation,
            'reactions' => array_values($reactions),
            'pins' => array_values($pins),
            'nodes' => $nodes,
            'viewer_read_position' => $actor->last_read_position ?? null,
            'high_position' => $high,
        ];
    }

    private function model(Space $space, string $entity, string $table): Model
    {
        $class = $space->model($entity);
        $model = Values::model(new $class);
        $model->setConnection($space->connectionName());
        $model->setTable($space->table($table));

        return $model;
    }

    /**
     * @return array<string, mixed>
     */
    private function messageRow(Message $message, bool $hiddenForViewer = false): array
    {
        $deleted = $message->trashed() || $hiddenForViewer;
        $rawStatus = $message->getAttribute('status');
        $status = $rawStatus instanceof MessageStatus ? $rawStatus : MessageStatus::tryFrom(Values::string($rawStatus));
        $visible = ! $hiddenForViewer && MessageVisibility::stream()->shows($message);
        $sender = ActorRef::of(Values::string($message->sender_type), Values::string($message->sender_id));

        // A deleted, pending or hidden row is a tombstone: nothing it carried beyond its place in the stream — not its
        // sender, kind, type, edit time, silence, references or content.
        return [
            'id' => Values::string($message->getKey()),
            'channel_id' => Values::string($message->channel_id),
            'sender' => $visible ? ['type' => $sender->type, 'id' => $sender->id] : null,
            'sender_kind' => $visible ? $this->senderKind($sender)?->value : null,
            'type' => $visible ? ($message->getAttribute('type') instanceof BackedEnum ? $message->getAttribute('type')->value : Values::string($message->getAttribute('type'))) : null,
            'status' => $status?->value,
            'created_at' => $this->timestamp($message, 'created_at'),
            'updated_at' => $this->timestamp($message, 'updated_at'),
            'edited_at' => $visible ? $message->edited_at?->toIso8601String() : null,
            'silent' => $visible ? $message->silent : null,
            'reply_to_id' => $visible && $message->reply_to_id !== null ? Values::string($message->reply_to_id) : null,
            'parent_id' => $visible && $message->parent_id !== null ? Values::string($message->parent_id) : null,
            'client_message_id' => $visible ? $message->client_message_id : null,
            'extra_data' => $visible ? $message->getAttribute('extra_data') : null,
            'position' => $message->position,
            'revision' => $message->revision,
            'visible' => $visible,
            'deleted' => $deleted,
            'body' => $visible ? $message->body : null,
            'content' => $visible ? $message->content : null,
        ];
    }

    private function senderKind(ActorRef $sender): ?ActorKind
    {
        try {
            return $this->actors->kindOf($sender);
        } catch (UnknownActorTypeException) {
            return null;
        }
    }

    private function timestamp(Model $message, string $attribute): ?string
    {
        $value = $message->getAttribute($attribute);

        return $value instanceof DateTimeInterface ? $value->format(DATE_ATOM) : null;
    }

    /**
     * @return RecoveryRead
     */
    private function emptyRead(string $spaceId): array
    {
        return [
            'found' => false,
            'space' => $spaceId,
            'active_member' => false,
            'channel' => null,
            'members' => [],
            'removed_members' => [],
            'messages' => [],
            'history_continuation' => null,
            'reactions' => [],
            'pins' => [],
            'nodes' => [],
            'viewer_read_position' => null,
            'high_position' => 0,
        ];
    }
}
