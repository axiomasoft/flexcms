<?php

declare(strict_types=1);

namespace Flex\CustomFields\Schemas\Internal;

use Flex\CustomFields\Schemas\Contracts\FieldCatalogue;
use Flex\CustomFields\Schemas\Data\FieldSchemaSnapshot;
use Flex\CustomFields\Types\Contracts\FieldTypes;
use Flex\Foundation\Context\Contracts\WorkScopeRunner;
use Flex\Foundation\Data\Contracts\FieldUsePolicy;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Foundation\Data\Data\FieldSelection;
use Flex\Foundation\Data\Data\FieldUseRequest;
use Flex\Foundation\Data\Enums\FieldUse;
use Flex\Foundation\Data\Enums\FieldUsePlanKind;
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
