<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Schemas\Internal;

use FlexCMS\CustomFields\Schemas\Contracts\FieldCatalogue;
use FlexCMS\CustomFields\Schemas\Data\FieldSchemaSnapshot;
use FlexCMS\CustomFields\Types\Contracts\FieldTypes;
use FlexCMS\Foundation\Context\Contracts\WorkScopeRunner;
use FlexCMS\Foundation\Data\Contracts\FieldUsePolicy;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\EntityHandle;
use FlexCMS\Foundation\Data\Data\FieldSelection;
use FlexCMS\Foundation\Data\Data\FieldUseRequest;
use FlexCMS\Foundation\Data\Enums\FieldUse;
use FlexCMS\Foundation\Data\Enums\FieldUsePlanKind;
use Illuminate\Database\DatabaseManager;
use Packman\Attributes\Internal;

#[Internal]
final readonly class DatabaseFieldCatalogue implements FieldCatalogue
{
    public function __construct(private WorkScopeRunner $runner, private DatabaseManager $database, private DatabaseSchemaHeads $heads,
        private FieldUsePolicy $policy, private FieldTypes $types) {}

    public function snapshot(DataScope $scope, EntityHandle $entity): FieldSchemaSnapshot
    {
        return $this->runner->run(scope: $scope, work: function () use ($scope, $entity): FieldSchemaSnapshot {
            $db = $this->database->connection();

            return $db->transaction(function () use ($db, $scope, $entity): FieldSchemaSnapshot {
                $schema = $this->heads->effective(db: $db, scope: $scope, entity: $entity)->schema;
                $fields = [];
                $operators = [];
                foreach ($schema->fields as $id => $field) {
                    $uses = [];
                    $resolved = $this->types->resolve(type: $field->type, version: $field->codecVersion);
                    $type = $resolved->definition();
                    foreach ($field->uses as $use) {
                        if (! $field->permits($use, $type)) {
                            continue;
                        }
                        $grant = $this->policy->plan(scope: $scope, entity: $entity, request: new FieldUseRequest(fields: new FieldSelection([$id]), use: $use));

                        if ($grant->kind === FieldUsePlanKind::Unconditional || ($grant->kind === FieldUsePlanKind::ScopedPredicate && $grant->recordIds !== [])) {
                            $uses[] = $use->value;
                        }
                    }

                    if ($uses !== []) {
                        $data = $field->toArray();
                        $data['uses'] = $uses;
                        $fields[$id] = SchemaImage::hydrate($data);

                        if (in_array(FieldUse::Filter->value, $uses, true)) {
                            $operators[$id] = $resolved->operators($field);
                        }
                    }
                }

                return new FieldSchemaSnapshot(entity: $entity, revision: $schema->revision, mappingDigest: $schema->mappingDigest, fields: $fields, operators: $operators);
            });
        });
    }
}
