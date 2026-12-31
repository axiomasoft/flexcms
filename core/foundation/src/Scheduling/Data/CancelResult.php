<?php

declare(strict_types=1);

namespace Flex\Foundation\Scheduling\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class CancelResult
{
    public function __construct(public string $status) {}
}
