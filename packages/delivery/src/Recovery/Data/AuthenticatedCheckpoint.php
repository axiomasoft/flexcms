<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery\Data;

final readonly class AuthenticatedCheckpoint
{
    public function __construct(
        public string $installationId,
        public string $restoreEpoch,
        public int $position,
        public string $digest,
        public string $mac,
    ) {}
}
