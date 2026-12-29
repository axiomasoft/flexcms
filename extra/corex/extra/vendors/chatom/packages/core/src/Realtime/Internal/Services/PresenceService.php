<?php

declare(strict_types=1);

namespace Chatom\Realtime\Internal\Services;

use Carbon\CarbonInterface;
use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\ChatManager;
use Chatom\Configuration\Internal\Settings\PresenceSettings;
use Chatom\Events\Contracts\EventEnvelopeFactory;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Realtime\Contracts\PresenceStore;
use Chatom\Realtime\Events\PresenceChanged;
use Chatom\Realtime\Internal\Contracts\HighScalePresenceStore;
use Chatom\Realtime\Internal\Drivers\NullBroadcastDriver;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use Throwable;

/**
 * Online presence, EPHEMERAL by design: an actor's online state is a
 * short-TTL heartbeat key in the PresenceStore (Redis/Cache/Array), never the
 * database. A client calls heartbeat() on an interval; the key self-expires, so a
 * dropped client goes offline without an explicit signal.
 *
 * Key shape: ScopeResolver::actorKey('online', …) = "chatom:online:{tenant|central}:{type}:{id}"
 * — the same key NotifyOfflineMembers reads
 * to decide offline push fan-out. PresenceChanged fires only on a real
 * transition (offline -> online on the first heartbeat, online -> offline on
 * markOffline), not on every refreshing heartbeat.
 */
#[Internal]
final readonly class PresenceService
{
    public function __construct(
        private PresenceSettings $settings,
        private PresenceStore $presence,
        private ChannelRepository $channels,
        private Dispatcher $events,
        private ActorDirectory $actors,
        private ChatManager $manager,
        private SpaceDefinitions $spaces,
        private ScopeResolver $scopes,
        private EventEnvelopeFactory $envelopes,
    ) {}

    /**
     * Refresh an actor's online heartbeat (TTL). Fires PresenceChanged(online)
     * only when this is the transition from offline to online.
     */
    public function heartbeat(Actor $actor): void
    {
        $key = $this->key($actor);

        if ($this->presence instanceof HighScalePresenceStore) {
            $becameOnline = $this->presence->touchIfAbsent($key, $this->settings->heartbeatTtl);
        } else {
            $becameOnline = ! $this->presence->exists($key);
            $this->presence->touch($key, $this->settings->heartbeatTtl);
        }

        if ($becameOnline) {
            try {
                $this->changed($actor, true, $this->lastSeen($actor));
            } catch (Throwable $error) {
                $this->presence->forget($key);

                throw $error;
            }
        }
    }

    /**
     * Force an actor offline (clears the heartbeat key) and fire
     * PresenceChanged(offline) when they were online.
     */
    public function markOffline(Actor $actor): void
    {
        $key = $this->key($actor);

        if (! $this->presence->exists($key)) {
            return;
        }

        $lastSeen = $this->lastSeen($actor);
        $this->presence->forget($key);

        try {
            $this->changed($actor, false, $lastSeen);
        } catch (Throwable $error) {
            $this->presence->touch($key, $this->settings->heartbeatTtl);

            throw $error;
        }
    }

    /**
     * Whether the actor's heartbeat is still live.
     */
    public function isOnline(Actor $actor): bool
    {
        return $this->presence->exists($this->key($actor));
    }

    /**
     * The ids of a channel's active members who are currently online.
     *
     * @return Collection<int, string>
     */
    public function onlineInChannel(Channel $channel): Collection
    {
        $space = $channel->chatomSpaceId();
        $channelId = Values::string($channel->getKey());
        $online = [];
        $cursor = null;

        do {
            $page = $this->channels->paginateMembers($channelId, $cursor, 200, $space);
            $refsByKey = [];
            $keys = [];

            foreach ($page->items() as $member) {
                $ref = ActorRef::of($member->actor_type, $member->actor_id);
                $key = $this->scopes->actorKey('online', $ref);
                $refsByKey[$key] = (string) $ref;
                $keys[] = $key;
            }

            if ($keys !== []) {
                $live = $this->existsMany($keys);
                foreach ($refsByKey as $entryKey => $actorString) {
                    if ($live[$entryKey] ?? false) {
                        $online[] = $actorString;
                    }
                }
            }

            $cursor = $page->nextCursor()?->encode();
        } while ($cursor !== null);

        return collect($online);
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, bool>
     */
    private function existsMany(array $keys): array
    {
        if ($this->presence instanceof HighScalePresenceStore) {
            return $this->presence->existsMany($keys);
        }

        $live = [];

        foreach ($keys as $key) {
            $live[$key] = $this->presence->exists($key);
        }

        return $live;
    }

    /**
     * When the actor was last seen online (their last heartbeat), or null when
     * never seen / expired.
     */
    public function lastSeen(Actor $actor): ?CarbonInterface
    {
        return $this->presence->lastTouchedAt($this->key($actor));
    }

    private function changed(Actor $actor, bool $online, ?CarbonInterface $lastSeen): void
    {
        $ref = $this->actors->refOf($actor);
        $this->events->dispatch(new PresenceChanged(actor: $ref, online: $online));
        foreach ($this->spaces->all() as $space) {
            $broadcast = $this->manager->broadcastDriver($space->driverOverride('broadcast'));

            if ($broadcast instanceof NullBroadcastDriver) {
                continue;
            }
            foreach ($this->channels->getForUser($ref, $space->getId()) as $channel) {
                $channelId = Values::string($channel->getKey());
                $broadcast->toPresence(
                    $space->spaceId(),
                    $channelId,
                    resolve(EventFamilyRegistry::class)->requireWire('presence.changed')->type(),
                    $this->envelopes->wrap('presence.changed', 'presence.changed:'.Str::uuid7(), [
                        'actor' => get_object_vars($ref), 'online' => $online,
                        'last_seen_at' => $lastSeen?->format(DATE_ATOM),
                    ], $space->getId(), $ref, subject: 'channels/'.$channelId)->toArray(),
                );
            }
        }
    }

    private function key(Actor $actor): string
    {
        return $this->scopes->actorKey('online', $this->actors->refOf($actor));
    }
}
