<?php

declare(strict_types=1);

namespace Chatom\Channels\Data;

use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Spaces\Data\SpaceId;
use DateTimeImmutable;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ChannelView
{
    /**
     * @param  array<string, mixed>|null  $settings
     * @param  array<string, mixed>|null  $extraData
     */
    public function __construct(
        public ChannelId $id,
        public SpaceId $space,
        public string $type,
        public ?string $name,
        public ?string $title,
        public bool $frozen,
        public int $revision,
        public int $memberCount,
        ?array $settings,
        ?array $extraData,
        public ?DateTimeImmutable $lastMessageAt,
        public ?DateTimeImmutable $archivedAt,
        public ?DateTimeImmutable $lockedAt,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
        $this->settings = $settings === null ? null : ImmutableJson::object($settings);
        $this->extraData = $extraData === null ? null : ImmutableJson::object($extraData);
    }

    /** @var array<string, mixed>|null */
    public ?array $settings;

    /** @var array<string, mixed>|null */
    public ?array $extraData;
}
