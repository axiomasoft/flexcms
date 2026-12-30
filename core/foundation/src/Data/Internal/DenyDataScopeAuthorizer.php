<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Data\Internal;

use FlexCMS\Foundation\Data\Contracts\DataScopeAuthorizer;
use FlexCMS\Foundation\Data\Contracts\FieldUsePolicy;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\DataScopeAccessDecision;
use FlexCMS\Foundation\Data\Data\EntityHandle;
use FlexCMS\Foundation\Data\Data\FieldSelection;
use FlexCMS\Foundation\Data\Data\FieldUsePlan;
use FlexCMS\Foundation\Data\Data\FieldUseRequest;
use FlexCMS\Foundation\Data\Data\RecordRef;
use FlexCMS\Foundation\Data\Enums\FieldUse;
use Packman\Attributes\Internal;

#[Internal]
final class DenyDataScopeAuthorizer implements DataScopeAuthorizer, FieldUsePolicy
{
    public function authorize(DataScope $scope, RecordRef $record, FieldSelection $fields, FieldUse $use): DataScopeAccessDecision
    {
        return new DataScopeAccessDecision(allowed: false, reasonCode: 'deny.default');
    }

    public function plan(DataScope $scope, EntityHandle $entity, FieldUseRequest $request): FieldUsePlan
    {
        return FieldUsePlan::denied();
    }
}
