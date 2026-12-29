<?php

declare(strict_types=1);

namespace Chatom\Spaces\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class FindSpace
{
    public function __construct(public SpaceId $space) {}
}
