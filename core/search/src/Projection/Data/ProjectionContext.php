<?php

declare(strict_types=1);

namespace FlexCMS\Search\Projection\Data;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\EntityHandle;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class ProjectionContext
{
    public function __construct(public DataScope $scope, public EntityHandle $entity) {}
}
