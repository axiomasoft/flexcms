<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Reads;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use DateTimeImmutable;
use DateTimeInterface;
use Packman\Attributes\Internal;
use UnexpectedValueException;

#[Internal]
final class SnapshotMapper
{
    /** @param array<string, mixed> $row */
    public static function message(array $row): MessageSnapshot
    {
        $content = $row['content'] ?? null;

        if (is_string($content)) {
            $content = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
        }

        return new MessageSnapshot(
            MessageId::from(Values::string($row['id'])), ChannelId::from(Values::string($row['channel_id'])),
            ActorRef::of(Values::string($row['sender_type']), Values::string($row['sender_id'])),
            $row['type'] instanceof MessageType ? $row['type'] : MessageType::from(Values::string($row['type'])),
            $row['status'] instanceof MessageStatus ? $row['status'] : MessageStatus::from(Values::string($row['status'])),
            MessageDocument::fromArray(is_array($content) ? Values::record($content) : ['type' => 'doc', 'content' => []]),
            Values::string($row['body'] ?? ''), (bool) ($row['silent'] ?? false),
            self::id($row['parent_id'] ?? null), self::id($row['thread_root_id'] ?? null), self::id($row['reply_to_id'] ?? null),
            Values::integer($row['position'] ?? 0), Values::integer($row['revision'] ?? 0),
            self::date($row['created_at']) ?? new DateTimeImmutable('@0'),
            self::date($row['updated_at']) ?? new DateTimeImmutable('@0'),
            self::date($row['edited_at'] ?? null),
        );
    }

    /** @param array<string, mixed> $row */
    public static function channel(SpaceId $space, array $row): ChannelSnapshot
    {
        return new ChannelSnapshot(
            ChannelId::from(Values::string($row['id'])), $space, Values::string($row['type']), self::nullableString($row['name'] ?? null), self::nullableString($row['title'] ?? null),
            (bool) ($row['frozen'] ?? false), Values::integer($row['revision'] ?? 0), Values::integer($row['member_count'] ?? 0),
            self::date($row['last_message_at'] ?? null), self::date($row['archived_at'] ?? null), self::date($row['locked_at'] ?? null),
            self::date($row['created_at']) ?? new DateTimeImmutable('@0'), self::date($row['updated_at']) ?? new DateTimeImmutable('@0'),
        );
    }

    private static function id(mixed $value): ?MessageId
    {
        if ($value === null || is_string($value) || is_int($value)) {
            return $value === null ? null : MessageId::from($value);
        }

        throw new UnexpectedValueException('Invalid stored message ID.');
    }

    private static function date(mixed $value): ?DateTimeImmutable
    {
        if ($value === null || is_string($value) || $value instanceof DateTimeInterface) {
            return $value === null ? null : ($value instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($value) : new DateTimeImmutable($value));
        }

        throw new UnexpectedValueException('Invalid stored timestamp.');
    }

    private static function nullableString(mixed $value): ?string
    {
        return $value === null ? null : Values::string($value);
    }
}
