<?php

declare(strict_types=1);

namespace Flex\Foundation\Data\Internal;

use Flex\Foundation\Data\Contracts\DataScopeAuthorizer;
use Flex\Foundation\Data\Contracts\FieldUsePolicy;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\DataScopeAccessDecision;
use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Foundation\Data\Data\FieldSelection;
use Flex\Foundation\Data\Data\FieldUsePlan;
use Flex\Foundation\Data\Data\FieldUseRequest;
use Flex\Foundation\Data\Data\RecordRef;
use Flex\Foundation\Data\Enums\FieldUse;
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
