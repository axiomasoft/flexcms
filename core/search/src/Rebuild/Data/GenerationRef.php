<?php

declare(strict_types=1);

namespace Flex\Search\Rebuild\Data;

use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class GenerationRef
{
    public function __construct(public int $value) {}
}
