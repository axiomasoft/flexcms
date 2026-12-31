<?php

declare(strict_types=1);

namespace FlexCMS\Chat;

use InvalidArgumentException;

final readonly class ChatThreadRef
{
    public function __construct(
        public string $spaceId,
        public string $channelId,
        public string $subjectType,
        public string $subjectId,
        public string $siteKey,
    ) {
        self::assertNonEmptyBounded($spaceId, 'spaceId', 128);
        self::assertNonEmptyBounded($channelId, 'channelId', 64);
        self::assertNonEmptyBounded($subjectType, 'subjectType', 64);
        self::assertNonEmptyBounded($subjectId, 'subjectId', 128);
        self::assertNonEmptyBounded($siteKey, 'siteKey', 64);
    }

    public function equals(self $other): bool
    {
        return $this->spaceId === $other->spaceId
            && $this->channelId === $other->channelId
            && $this->subjectType === $other->subjectType
            && $this->subjectId === $other->subjectId
            && $this->siteKey === $other->siteKey;
    }

    /** @return array{spaceId: string, channelId: string, subjectType: string, subjectId: string, siteKey: string} */
    public function toArray(): array
    {
        return [
            'spaceId' => $this->spaceId,
            'channelId' => $this->channelId,
            'subjectType' => $this->subjectType,
            'subjectId' => $this->subjectId,
            'siteKey' => $this->siteKey,
        ];
    }

    private static function assertNonEmptyBounded(string $value, string $field, int $maxLength): void
    {
        if ($value === '' || trim($value) !== $value || strlen($value) > $maxLength) {
            throw new InvalidArgumentException("invalid_chat_thread_ref:{$field}");
        }
    }
}
