<?php

declare(strict_types=1);

namespace Flex\Foundation\Data\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Foundation\Data\Data\FieldUsePlan;
use Flex\Foundation\Data\Data\FieldUseRequest;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface FieldUsePolicy
{
    public function plan(DataScope $scope, EntityHandle $entity, FieldUseRequest $request): FieldUsePlan;
}
