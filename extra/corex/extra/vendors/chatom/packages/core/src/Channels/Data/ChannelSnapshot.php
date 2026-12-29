<?php

declare(strict_types=1);

namespace Chatom\Channels\Data;

use Chatom\Spaces\Data\SpaceId;
use DateTimeImmutable;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ChannelSnapshot
{
    public function __construct(
        public ChannelId $id,
        public SpaceId $space,
        public string $type,
        public ?string $name,
        public ?string $title,
        public bool $frozen,
        public int $revision,
        public int $memberCount,
        public ?DateTimeImmutable $lastMessageAt,
        public ?DateTimeImmutable $archivedAt,
        public ?DateTimeImmutable $lockedAt,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {}
}
