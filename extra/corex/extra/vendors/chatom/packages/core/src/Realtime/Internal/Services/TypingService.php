<?php

declare(strict_types=1);

namespace Chatom\Realtime\Internal\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\ChatManager;
use Chatom\Configuration\Internal\Settings\PresenceSettings;
use Chatom\Events\Contracts\EventEnvelopeFactory;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Realtime\Contracts\PresenceStore;
use Chatom\Realtime\Events\TypingStarted;
use Chatom\Realtime\Events\TypingStopped;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;

/**
 * Typing indicators, EPHEMERAL by design: state is a short-TTL key in the
 * PresenceStore (Redis/Cache/Array), never the database. start/stop touch/forget
 * the key and broadcast over the channel's space BroadcastDriver (Null = silent),
 * so typing never persists and never fans out through the message tables.
 *
 * Key shape: "typing:{digest}:{spaceId}:{channelId}:{userId}". Overlapping
 * channel ids on two spaces never share a live typing key.
 */
#[Internal]
final readonly class TypingService
{
    public function __construct(
        private PresenceSettings $settings,
        private PresenceStore $presence,
        private ChatManager $manager,
        private Dispatcher $events,
        private ScopeResolver $scopes,
        private ActorDirectory $actors,
        private EventEnvelopeFactory $envelopes,
    ) {}

    /**
     * Mark an actor as typing in a channel (refreshes the TTL), fire TypingStarted
     * and broadcast it on the channel's presence channel.
     */
    public function start(Channel $channel, Actor $actor): void
    {
        $space = $this->scopes->spaceFromModel($channel);
        $key = $this->key(channel: $channel, actor: $actor);
        $ttl = $this->typingTtlFor($space);
        $lastTouched = $this->presence->lastTouchedAt($key);
        $this->presence->touch($key, $ttl);

        $coalesceWindow = max(1, intdiv($ttl, 2));

        if ($lastTouched instanceof CarbonInterface && (CarbonImmutable::now()->getTimestamp() - $lastTouched->getTimestamp()) < $coalesceWindow) {
            return;
        }

        $this->events->dispatch(new TypingStarted(space: SpaceId::from($this->scopes->spaceIdFromModel($channel)), channel: ChannelId::from(Values::string($channel->getKey())), actor: $this->actors->refOf($actor)));

        $this->broadcast(channel: $channel, actor: $actor, event: 'typing.started');
    }

    /**
     * Clear an actor's typing key in a channel, fire TypingStopped and broadcast
     * it when the actor was actually typing.
     */
    public function stop(Channel $channel, Actor $actor): void
    {
        $key = $this->key(channel: $channel, actor: $actor);

        if (! $this->presence->exists($key)) {
            return;
        }

        $this->presence->forget($key);

        $this->events->dispatch(new TypingStopped(space: SpaceId::from($this->scopes->spaceIdFromModel($channel)), channel: ChannelId::from(Values::string($channel->getKey())), actor: $this->actors->refOf($actor)));

        $this->broadcast(channel: $channel, actor: $actor, event: 'typing.stopped');
    }

    /**
     * The ids of actors currently typing in a channel, read from the live typing
     * keys (expired keys are pruned by the store).
     *
     * @return Collection<int, string>
     */
    public function typingIn(Channel $channel): Collection
    {
        $prefix = $this->prefix($channel);

        return collect($this->presence->keys("{$prefix}*"))
            ->map(fn (string $key): string => substr($key, strlen($prefix)))
            ->values();
    }

    /**
     * Broadcast a typing event on the channel's presence channel over the space's
     * broadcast driver (space-override ?? configured).
     */
    private function broadcast(Channel $channel, Actor $actor, string $event): void
    {
        $space = $this->scopes->spaceFromModel($channel);

        $channelId = Values::string($channel->getKey());
        $data = [
            'channel_id' => $channelId,
            'actor' => get_object_vars($this->actors->refOf($actor)),
        ];

        if ($event === 'typing.started') {
            $data['ttl_seconds'] = $this->typingTtlFor($space);
        }

        $this->manager->broadcastDriver($space->driverOverride('broadcast'))->toPresence(
            $space->spaceId(),
            $channelId,
            resolve(EventFamilyRegistry::class)->requireWire($event)->type(),
            $this->envelopes->wrap(
                wireKey: $event,
                id: $event.':'.Str::uuid7(),
                data: $data,
                space: $space->getId(),
                actor: $this->actors->refOf($actor),
                subject: 'channels/'.$channelId,
            )->toArray(),
        );
    }

    private function typingTtlFor(Space $space): int
    {
        $override = $space->settingValue('presence.typing_ttl');

        return is_int($override) ? $override : $this->settings->typingTtl;
    }

    private function key(Channel $channel, Actor $actor): string
    {
        return $this->prefix($channel).$this->actors->refOf($actor);
    }

    private function prefix(Channel $channel): string
    {
        return $this->scopes->cacheKey('typing', $this->scopes->spaceIdFromModel($channel), Values::string($channel->getKey())).':';
    }
}
