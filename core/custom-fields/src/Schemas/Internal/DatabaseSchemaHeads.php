<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Schemas\Internal;

use FlexCMS\CustomFields\Schemas\Contracts\SchemaHeads;
use FlexCMS\CustomFields\Schemas\Data\FieldSchemaSnapshot;
use FlexCMS\CustomFields\Schemas\Data\LockedFieldMapping;
use FlexCMS\CustomFields\Schemas\Data\SchemaRevision;
use FlexCMS\Foundation\Context\Contracts\CurrentWorkScope;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\EntityHandle;
use FlexCMS\Foundation\Foundation\Laravel\ReferenceWrites;
use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Internal;
use stdClass;

#[Internal]
final readonly class DatabaseSchemaHeads implements SchemaHeads
{
    public function __construct(private CurrentWorkScope $current, private DeclaredSchema $declared) {}

    public function lockForWrite(ConnectionInterface $db, DataScope $scope, EntityHandle $entity): LockedFieldMapping
    {
        return $this->mapping(row: $this->row(db: $db, scope: $scope, entity: $entity), entity: $entity);
    }

    public function effective(ConnectionInterface $db, DataScope $scope, EntityHandle $entity): LockedFieldMapping
    {
        return $this->lockForWrite(db: $db, scope: $scope, entity: $entity);
    }

    public function row(ConnectionInterface $db, DataScope $scope, EntityHandle $entity, bool $exclusive = false, bool $allowManifestChange = false): stdClass
    {
        SchemaRows::transaction($db);
        $declared = $this->declared->image(context: $this->current->assert(scope: $scope, connection: $db), entity: $entity);
        $key = [...SchemaRows::logical($scope), 'entity' => $entity->value];
        $query = $db->table('sys_field_schema_heads')->where($key);
        $lock = $exclusive ? 'for update' : 'for share';
        $row = (clone $query)->lock($lock)->first();

        if ($row === null) {
            ReferenceWrites::enlist(connection: $db, scope: $scope, producer: 'flexcms/custom-fields', kind: 'schema-head', witness: ['entity' => $entity->value, 'entries' => $declared->entries]);
            $digest = $declared->digest();
            $inserted = $db->table('sys_field_schema_heads')->insertOrIgnoreReturning([...$key, 'mapping' => SchemaRows::json($declared->entries),
                'effective_revision' => $digest, 'mapping_digest' => $digest, 'manifest_digest' => $digest], ['entity'], ['account_id', 'account_incarnation', 'workspace_scope', 'entity']);

            if ($inserted->isNotEmpty()) {
                foreach (array_keys($declared->entries) as $id) {
                    $this->publishDefinition(db: $db, scope: $scope, entity: $entity, image: $declared, id: $id);
                    $this->reserve(db: $db, scope: $scope, entity: $entity, image: $declared, id: $id, operation: null);
                }
            }
            $row = (clone $query)->lock($lock)->first() ?? throw new SchemaConflict('head-bootstrap-conflict');
        }

        if (! $allowManifestChange && $row->manifest_digest !== $declared->digest()) {
            // A deployed revision is prospective until switch. A vanished contributor revokes eligibility immediately.
            $active = new SchemaImage(SchemaRows::decode($row->mapping));
            foreach (array_keys($active->entries) as $id) {
                if ($active->entry($id)['source'] === 'code' && (! isset($declared->entries[$id]) || $declared->definition($id)->owner !== $active->definition($id)->owner)) {
                    throw new SchemaConflict('declaring-owner-unavailable');
                }
            }
        }

        return $row;
    }

    public function declared(ConnectionInterface $db, DataScope $scope, EntityHandle $entity): SchemaImage
    {
        return $this->declared->image(context: $this->current->assert(scope: $scope, connection: $db), entity: $entity);
    }

    public function publishDefinition(ConnectionInterface $db, DataScope $scope, EntityHandle $entity, SchemaImage $image, string $id): void
    {
        $definition = $image->definition($id);
        $entry = $image->entry($id);
        $key = [...SchemaRows::logical($scope), 'entity' => $entity->value, 'field_id' => $id, 'revision' => $definition->revision];
        $digest = SchemaRows::digest($entry);
        $db->table('sys_attribute_definitions')->insertOrIgnore([...$key, 'storage_revision' => $entry['storage_revision'], 'owner' => $definition->owner,
            'provenance' => $entry['source'], 'definition' => SchemaRows::json($definition->toArray()), 'definition_digest' => $digest]);

        if ($db->table('sys_attribute_definitions')->where($key)->value('definition_digest') !== $digest) {
            throw new SchemaConflict('immutable-definition-conflict');
        }
    }

    public function reserve(ConnectionInterface $db, DataScope $scope, EntityHandle $entity, SchemaImage $image, string $id, ?string $operation): void
    {
        $key = [...SchemaRows::logical($scope), 'entity' => $entity->value, 'machine_key' => $image->definition($id)->machineKey];
        $db->table('sys_attribute_key_reservations')->insertOrIgnore([...$key, 'field_id' => $id, 'operation_id' => $operation]);

        if ($db->table('sys_attribute_key_reservations')->where($key)->value('field_id') !== $id) {
            throw new SchemaConflict('machine-key-reserved');
        }
    }

    private function mapping(stdClass $row, EntityHandle $entity): LockedFieldMapping
    {
        $image = new SchemaImage(SchemaRows::decode($row->mapping));
        $fields = $slots = $shadows = $shadowSlots = [];
        foreach (array_keys($image->entries) as $id) {
            $fields[$id] = $image->definition($id);
            $slots[$id] = SchemaValue::text($image->entry($id)['slot']);
        }
        $dual = $row->dual_write === null ? [] : SchemaRows::decode($row->dual_write);

        if ($dual !== []) {
            $id = SchemaValue::text($dual['field']);
            $shadows[$id] = SchemaImage::hydrate(SchemaValue::map($dual['definition']));
            $shadowSlots[$id] = SchemaValue::text($dual['slot']);
        }

        return new LockedFieldMapping(schema: new FieldSchemaSnapshot(entity: $entity, revision: new SchemaRevision(SchemaValue::text($row->effective_revision)),
            mappingDigest: SchemaValue::text($row->mapping_digest), fields: $fields), slots: $slots, shadows: $shadows, shadowSlots: $shadowSlots,
            converterId: SchemaValue::nullableText($dual['converter_id'] ?? null), converterVersion: isset($dual['converter_version']) ? SchemaValue::integer($dual['converter_version']) : null);
    }
}
