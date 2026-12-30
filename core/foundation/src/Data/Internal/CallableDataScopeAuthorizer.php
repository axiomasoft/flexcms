<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Data\Internal;

use Closure;
use FlexCMS\Foundation\Data\Contracts\DataScopeAuthorizer;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\DataScopeAccessDecision;
use FlexCMS\Foundation\Data\Data\FieldSelection;
use FlexCMS\Foundation\Data\Data\RecordRef;
use FlexCMS\Foundation\Data\Enums\FieldUse;
use Packman\Attributes\Internal;

#[Internal]
final readonly class CallableDataScopeAuthorizer implements DataScopeAuthorizer
{
    /** @param Closure(DataScope, RecordRef, FieldSelection, FieldUse):bool $predicate */
    public function __construct(private Closure $predicate) {}

    public function authorize(DataScope $scope, RecordRef $record, FieldSelection $fields, FieldUse $use): DataScopeAccessDecision
    {
        $allowed = ($this->predicate)($scope, $record, $fields, $use);

        return new DataScopeAccessDecision(allowed: $allowed, reasonCode: $allowed ? 'callable.allowed' : 'callable.denied');
    }
}
