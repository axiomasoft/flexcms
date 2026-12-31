<?php

declare(strict_types=1);

namespace Flex\Foundation\Data\Internal;

use Closure;
use Flex\Foundation\Data\Contracts\DataScopeAuthorizer;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\DataScopeAccessDecision;
use Flex\Foundation\Data\Data\FieldSelection;
use Flex\Foundation\Data\Data\RecordRef;
use Flex\Foundation\Data\Enums\FieldUse;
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
