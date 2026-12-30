<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Data\Contracts;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\EntityHandle;
use FlexCMS\Foundation\Data\Data\FieldUsePlan;
use FlexCMS\Foundation\Data\Data\FieldUseRequest;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface FieldUsePolicy
{
    public function plan(DataScope $scope, EntityHandle $entity, FieldUseRequest $request): FieldUsePlan;
}
