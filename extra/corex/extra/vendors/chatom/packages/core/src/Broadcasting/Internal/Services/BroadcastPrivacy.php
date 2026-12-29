<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Internal\Reads\ReadStorage;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule as MessageVisibility;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\CanonicalJson;
use Chatom\Support\Internal\KeyShape;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

/** Current owner state only. No captured grant or recipient roster is trusted. */
#[Internal]
final readonly class BroadcastPrivacy
{
    public function __construct(private ReadStorage $storage, private ChannelAccess $access,
        private Capabilities $capabilities, private ChannelTypeRegistry $types) {}

    public function channelPolicy(SpaceId $space, string $channel): ?string
    {
        $strategy = $this->storage->spaces->get($space)->idStrategyKey();

        if (! KeyShape::accepts($strategy, $channel)) {
            return null;
        }
        $row = $this->storage->query($space, 'channels')->where('id', KeyShape::bind($strategy, $channel))->whereNull('deleted_at')->first(['type', 'settings']);

        if ($row === null || ! $this->types->has(Values::string($row->type))) {
            return null;
        }

        return hash('sha256', json_encode(CanonicalJson::of(['type' => $row->type,
            'settings' => $row->settings === null ? null : json_decode(Values::string($row->settings), true, flags: JSON_THROW_ON_ERROR),
            'policy' => get_object_vars($this->types->get(Values::string($row->type)))]), JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $snapshot */
    public function allows(SpaceId $space, array $snapshot): bool
    {
        $channel = $snapshot['channel_id'] ?? null;
        $envelope = Values::record($snapshot['envelope'] ?? null);

        if (! is_string($channel) || ($envelope['chatomspace'] ?? null) !== $space->value
            || $this->channelPolicy($space, $channel) !== ($snapshot['channel_policy'] ?? null)) {
            return false;
        }
        $type = $envelope['type'] ?? null;
        $capability = match ($type) {
            'chatom.reaction.added', 'chatom.reaction.removed' => 'reactions',
            'chatom.message.pinned', 'chatom.message.unpinned' => 'pins',
            default => null,
        };

        if ($capability !== null && ! $this->capabilities->enabled($space, $capability)) {
            return false;
        }
        $strategy = $this->storage->spaces->get($space)->idStrategyKey();
        $boundChannel = KeyShape::bind($strategy, $channel);
        $recipient = $snapshot['recipient'] ?? null;

        if ($recipient !== null) {
            $recipient = Values::record($recipient);
            $actor = ActorRef::of(Values::string($recipient['type'] ?? null), Values::string($recipient['id'] ?? null));

            if (! $this->storage->query($space, 'members')->where('channel_id', $boundChannel)
                ->where('actor_type', $actor->type)->where('actor_id', $actor->id)->whereNull('left_at')->exists()
                || ! $this->access->view($space, ChannelId::from($channel), $actor)) {
                return false;
            }
        }
        $data = Values::record($envelope['data'] ?? null);

        if (in_array($type, ['chatom.message.hidden', 'chatom.message.deleted'], true)) {
            return true;
        }
        $message = $data['message_id'] ?? (in_array($type, ['chatom.message.created', 'chatom.message.updated', 'chatom.message.restored'], true) ? ($data['id'] ?? null) : null);

        if ($message === null) {
            return true;
        }

        if (! is_string($message) || ! KeyShape::accepts($strategy, $message)) {
            return false;
        }
        $query = $this->storage->query($space, 'messages')->where('id', KeyShape::bind($strategy, $message))->where('channel_id', $boundChannel);
        MessageVisibility::stream()->constrain($query);

        return $query->exists();
    }
}
