<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Views;

use ArrayObject;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelView;
use Chatom\Channels\Models\Channel;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\Values;
use DateTimeImmutable;
use DateTimeInterface;
use Packman\Attributes\Internal;

#[Internal]
final class ChannelViewMapper
{
    public function map(Channel $channel, Space $space): ChannelView
    {
        return new ChannelView(
            id: ChannelId::from(Values::string($channel->getKey())),
            space: SpaceId::from($space->getId()),
            type: Values::string($channel->getAttribute('type')),
            name: $this->nullableString($channel->getAttribute('name')),
            title: $this->nullableString($channel->getAttribute('title')),
            frozen: (bool) $channel->getAttribute('frozen'),
            revision: Values::integer($channel->revision),
            memberCount: Values::integer($channel->getAttribute('member_count')),
            settings: $this->array($channel->getAttribute('settings')),
            extraData: $this->array($channel->getAttribute('extra_data')),
            lastMessageAt: $this->date($channel->getAttribute('last_message_at')),
            archivedAt: $this->date($channel->getAttribute('archived_at')),
            lockedAt: $this->date($channel->getAttribute('locked_at')),
            createdAt: $this->date($channel->getAttribute('created_at')) ?? new DateTimeImmutable('@0'),
            updatedAt: $this->date($channel->getAttribute('updated_at')) ?? new DateTimeImmutable('@0'),
        );
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        return $value instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($value) : null;
    }

    /** @return array<string, mixed>|null */
    private function array(mixed $value): ?array
    {
        return $value instanceof ArrayObject ? Values::record($value->getArrayCopy()) : (is_array($value) ? Values::record($value) : null);
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
