<?php

declare(strict_types=1);

namespace FlexCMS\Intl\Territory\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class SuggestionLimits
{
    public function __construct(
        public int $timeoutSeconds = 2,
        public int $results = 20,
        public int $maxResponseBytes = 65536,
    ) {}
}
