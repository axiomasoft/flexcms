<?php

declare(strict_types=1);

namespace Chatom\Realtime\Internal\Services;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Realtime\Contracts\Realtime;
use Chatom\Realtime\Data\Heartbeat;
use Chatom\Realtime\Data\MarkOffline;
use Chatom\Realtime\Data\OnlineIn;
use Chatom\Realtime\Data\PresenceOf;
use Chatom\Realtime\Data\StartTyping;
use Chatom\Realtime\Data\StopTyping;
use Chatom\Realtime\Data\TypingIn;
use DateTimeImmutable;
use Packman\Attributes\Internal;

#[Internal]
final readonly class RealtimeApi implements Realtime
{
    public function __construct(
        private TypingService $typingService,
        private PresenceService $presenceService,
        private ChannelRepository $channels,
        private ActorDirectory $actors,
    ) {}

    public function startTyping(StartTyping $command): void
    {
        $this->typingService->start($this->channel($command->channel->value, $command->space?->value), $this->actors->resolve($command->actor));
    }

    public function stopTyping(StopTyping $command): void
    {
        $this->typingService->stop($this->channel($command->channel->value, $command->space?->value), $this->actors->resolve($command->actor));
    }

    public function typing(TypingIn $query): array
    {
        return array_values($this->typingService->typingIn($this->channel($query->channel->value, $query->space?->value))
            ->map(fn (string|int $id): ActorRef => ActorRef::parse($id))
            ->values()
            ->values()->all());
    }

    public function heartbeat(Heartbeat $command): void
    {
        $this->presenceService->heartbeat($this->actors->resolve($command->actor));
    }

    public function markOffline(MarkOffline $command): void
    {
        $this->presenceService->markOffline($this->actors->resolve($command->actor));
    }

    public function isOnline(PresenceOf $query): bool
    {
        return $this->presenceService->isOnline($this->actors->resolve($query->actor));
    }

    public function lastSeen(PresenceOf $query): ?DateTimeImmutable
    {
        return $this->presenceService->lastSeen($this->actors->resolve($query->actor))?->toDateTimeImmutable();
    }

    public function online(OnlineIn $query): array
    {
        return array_values($this->presenceService->onlineInChannel($this->channel($query->channel->value, $query->space?->value))
            ->map(fn (string|int $id): ActorRef => ActorRef::parse($id))
            ->values()
            ->values()->all());
    }

    private function channel(string $id, ?string $space): Channel
    {
        return $this->channels->find($id, $space)
            ?? throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$id}].");
    }
}
