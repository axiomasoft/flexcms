<?php

declare(strict_types=1);

namespace FlexCMS\Content\Blueprints\Snapshots;

final readonly class SnapshotCheck
{
    public const string STATUS_UNCHANGED = 'unchanged';

    public const string STATUS_SOURCE_CHANGED = 'source_changed';

    public const string STATUS_DENIED = 'denied';

    private function __construct(
        public string $status,
        public ?string $expectedDigest,
        public ?string $actualDigest,
        public ?string $reason = null,
    ) {}

    public static function unchanged(string $digest): self
    {
        return new self(self::STATUS_UNCHANGED, $digest, $digest, null);
    }

    public static function sourceChanged(string $expected, string $actual): self
    {
        return new self(self::STATUS_SOURCE_CHANGED, $expected, $actual, 'source_digest_mismatch');
    }

    public static function denied(string $reason): self
    {
        return new self(self::STATUS_DENIED, null, null, $reason);
    }
}
