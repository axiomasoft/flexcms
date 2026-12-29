<?php

declare(strict_types=1);

namespace Chatom\Search\Internal;

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Messages\Internal\Reads\ReadStorage;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule as MessageVisibility;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\CanonicalJson;
use Chatom\Support\Internal\KeyShape;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

/** Recheck current owner state; captured documents grant no authority to publish. */
#[Internal]
final readonly class SearchProjectionPrivacy
{
    public function __construct(private ReadStorage $storage, private ChannelTypeRegistry $types) {}

    public function policy(SpaceId $space, string $channel): ?string
    {
        $strategy = $this->storage->spaces->get($space)->idStrategyKey();

        if (! KeyShape::accepts($strategy, $channel)) {
            return null;
        }
        $row = $this->storage->query($space, 'channels')->where('id', KeyShape::bind($strategy, $channel))->whereNull('deleted_at')->first(['type', 'settings']);

        if ($row === null || ! $this->types->has(Values::string($row->type))) {
            return null;
        }
        $settings = $row->settings === null ? [] : Values::record(json_decode(Values::string($row->settings), true, flags: JSON_THROW_ON_ERROR));

        if (($settings['private'] ?? false) === true) {
            return null;
        }

        return hash('sha256', json_encode(CanonicalJson::of([
            'type' => $row->type,
            'settings' => $settings,
            'policy' => get_object_vars($this->types->get(Values::string($row->type))),
        ]), JSON_THROW_ON_ERROR));
    }

    public function allows(SpaceId $space, string $message, string $channel, int $revision, string $policy): bool
    {
        if ($this->policy($space, $channel) !== $policy) {
            return false;
        }
        $strategy = $this->storage->spaces->get($space)->idStrategyKey();

        if (! KeyShape::accepts($strategy, $message) || ! KeyShape::accepts($strategy, $channel)) {
            return false;
        }
        $query = $this->storage->query($space, 'messages')
            ->where('id', KeyShape::bind($strategy, $message))
            ->where('channel_id', KeyShape::bind($strategy, $channel))
            ->where('revision', $revision);
        MessageVisibility::stream()->constrain($query);

        return $query->exists();
    }
}
