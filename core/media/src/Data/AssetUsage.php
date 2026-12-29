<?php

declare(strict_types=1);

namespace CoreX\Media\Data;

final readonly class AssetUsage
{
    public function __construct(
        public string $ownerKind,
        public string $ownerId,
        public string $slotKey,
        public string $reason = '',
    ) {}
}
