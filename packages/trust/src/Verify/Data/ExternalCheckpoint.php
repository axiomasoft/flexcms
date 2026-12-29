<?php

declare(strict_types=1);

namespace FlexCMS\Trust\Verify\Data;

final readonly class ExternalCheckpoint
{
    public function __construct(
        public string $stream,
        public int $sequence,
        public string $digest,
    ) {}
}
