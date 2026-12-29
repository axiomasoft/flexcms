<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Views;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Pins\Data\PinView;
use Chatom\Pins\Models\Pin;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Support\Internal\Values;
use DateTimeImmutable;
use DateTimeInterface;
use Packman\Attributes\Internal;

#[Internal]
final readonly class PinViewMapper
{
    public function __construct(
        private MessageViewMapper $messages,
        private ScopeResolver $scopes,
    ) {}

    public function map(Pin $pin, ?MessageView $messageView = null): PinView
    {
        $pinnedAt = $pin->getAttribute('pinned_at');

        return new PinView(
            id: Values::string($pin->getKey()),
            channel: ChannelId::from($pin->channel_id),
            message: MessageId::from($pin->message_id),
            pinnedBy: ActorRef::of($pin->pinned_by_type, $pin->pinned_by_id),
            pinnedAt: $pinnedAt instanceof DateTimeInterface
                ? DateTimeImmutable::createFromInterface($pinnedAt)
                : new DateTimeImmutable('@0'),
            messageView: $pin->relationLoaded('message') && $pin->message !== null
                ? $messageView ?? $this->messages->map($pin->message, $this->scopes->spaceFromModel($pin->message), loadContributions: false)
                : null,
        );
    }

    /** @param array<int, Pin> $rows
     * @return list<PinView>
     */
    public function mapMany(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            if ($row->relationLoaded('message') && $row->message !== null) {
                $space = $this->scopes->spaceIdFromModel($row->message);
                $groups[$space][Values::string($row->message->getKey())] = $row->message;
            }
        }
        $messages = [];
        foreach ($groups as $space => $group) {
            $messages[$space] = $this->messages->mapMany(array_values($group), $this->scopes->space($space), loadContributions: false);
        }

        return array_map(function (Pin $row) use ($messages): PinView {
            $view = $row->relationLoaded('message') && $row->message !== null
                ? $messages[$this->scopes->spaceIdFromModel($row->message)][Values::string($row->message->getKey())] ?? null
                : null;

            return $this->map($row, $view);
        }, array_values($rows));
    }
}
