<?php

declare(strict_types=1);

namespace Flex\Search\Projection\Data;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\EntityHandle;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class ProjectionContext
{
    public function __construct(public DataScope $scope, public EntityHandle $entity) {}
}
