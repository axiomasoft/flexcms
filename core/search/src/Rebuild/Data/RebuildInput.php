<?php

declare(strict_types=1);

namespace Flex\Search\Rebuild\Data;

use Flex\Foundation\Data\Data\EntityHandle;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class RebuildInput
{
    public function __construct(public EntityHandle $entity) {}
}
