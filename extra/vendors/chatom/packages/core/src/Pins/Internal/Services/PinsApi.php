<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Services;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Pins\Contracts\Pins;
use Chatom\Pins\Data\ListPins;
use Chatom\Pins\Data\PinMessage;
use Chatom\Pins\Data\PinView;
use Chatom\Pins\Data\UnpinMessage;
use Chatom\Pins\Internal\Views\PinViewMapper;
use Chatom\Support\Data\Page;
use Packman\Attributes\Internal;

#[Internal]
final readonly class PinsApi implements Pins
{
    public function __construct(
        private PinService $pins,
        private MessageRepository $messages,
        private ChannelRepository $channels,
        private ActorDirectory $actors,
        private PinViewMapper $views,
    ) {}

    public function pin(PinMessage $command): PinView
    {
        return $this->views->map($this->pins->pin(
            message: $this->messages->find($command->message->value, $command->space?->value)
                ?? throw MessageNotFoundException::forMessage("Unknown chatom message [{$command->message->value}]."),
            actor: $this->actors->resolve($command->actor),
        ));
    }

    public function unpin(UnpinMessage $command): void
    {
        $this->pins->unpin(
            message: $this->messages->find($command->message->value, $command->space?->value)
                ?? throw MessageNotFoundException::forMessage("Unknown chatom message [{$command->message->value}]."),
            actor: $this->actors->resolve($command->actor),
        );
    }

    public function list(ListPins $query): Page
    {
        $channel = $this->channels->find($query->channel->value, $query->space?->value)
            ?? throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$query->channel->value}].");

        $page = $this->pins->pinsFor($channel, $query->cursor, $query->limit);
        $views = $this->views->mapMany($page->items());

        return new Page(items: $views, nextCursor: $page->nextCursor()?->encode());
    }
}
