<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Schemas\Internal;

use FlexCMS\CustomFields\Errors\Enums\CustomFieldsErrorCode;
use FlexCMS\CustomFields\Errors\Exceptions\FieldFailure;
use FlexCMS\Foundation\Data\Contracts\DataScopeAuthorizer;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\EntityHandle;
use FlexCMS\Foundation\Data\Data\FieldSelection;
use FlexCMS\Foundation\Data\Data\RecordRef;
use FlexCMS\Foundation\Data\Enums\FieldUse;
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
