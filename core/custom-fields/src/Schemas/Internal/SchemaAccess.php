<?php

declare(strict_types=1);

namespace Flex\CustomFields\Schemas\Internal;

use Flex\CustomFields\Errors\Enums\CustomFieldsErrorCode;
use Flex\CustomFields\Errors\Exceptions\FieldFailure;
use Flex\Foundation\Data\Contracts\DataScopeAuthorizer;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Foundation\Data\Data\FieldSelection;
use Flex\Foundation\Data\Data\RecordRef;
use Flex\Foundation\Data\Enums\FieldUse;
use Packman\Attributes\Internal;

#[Internal]
final readonly class SchemaAccess
{
    public function __construct(private DataScopeAuthorizer $policy) {}

    public function manage(DataScope $scope, EntityHandle $entity, FieldUse $use = FieldUse::Write): void
    {
        if (! $this->policy->authorize(scope: $scope, record: new RecordRef(entity: 'fields.schema', id: $entity->value), fields: new FieldSelection([]), use: $use)->allowed) {
            throw new FieldFailure(CustomFieldsErrorCode::AccessDenied);
        }
    }
}
