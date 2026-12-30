<?php

declare(strict_types=1);

namespace Vaulter\Media\Schema;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Vaulter\Contracts\IdStrategy;
use Vaulter\Schema\HostKeyColumns;
use Vaulter\Schema\ModuleSchema;
use Vaulter\Schema\SchemaHelpers;
use Vaulter\Schema\ValueObjects\KeyColumnExpectation;

/** The tables the media module owns: content-addressed blobs, pins, model attachments, and materialized conversions. */
#[Internal]
final class MediaSchema implements ModuleSchema
{
    public function __construct(private readonly SchemaHelpers $helpers) {}

    /** @return list<string> the entity keys of the tables this schema owns, in dependency order */
    public function entities(): array
    {
        return [
            'blobs',
            'blob_references',
            'media_attachments',
            'media_conversions',
        ];
    }

    /** @return list<KeyColumnExpectation> the key columns of the module's tables and the kind each must have: `HK` host key, `REF` entity id, `STRING` of a length */
    public function keyColumns(): array
    {
        return [
            new KeyColumnExpectation('blobs', 'tenant_id', 'HK'),
            new KeyColumnExpectation('blobs', 'storage_id', 'REF'),
            new KeyColumnExpectation('media_attachments', 'tenant_id', 'HK'),
            new KeyColumnExpectation('media_attachments', 'model_id', 'HK'),
            new KeyColumnExpectation('media_attachments', 'blob_id', 'REF'),
            new KeyColumnExpectation('media_conversions', 'attachment_id', 'REF'),
            new KeyColumnExpectation('media_conversions', 'blob_id', 'REF'),
        ];
    }

    public function create(string $entity): void
    {
        $ids = $this->helpers->ids();

        $this->helpers->schemaConnection()->create($this->helpers->table($entity), function (Blueprint $table) use ($ids, $entity): void {
            match ($entity) {
                'blobs' => $this->defineBlobs(table: $table, ids: $ids),
                'blob_references' => $this->defineBlobReferences(table: $table, ids: $ids),
                'media_attachments' => $this->defineMediaAttachments(table: $table, ids: $ids),
                'media_conversions' => $this->defineMediaConversions(table: $table, ids: $ids),
                default => throw new InvalidArgumentException(sprintf('Unknown media entity [%s].', $entity)),
            };
        });
    }

    public function drop(string $entity): void
    {
        $this->helpers->schemaConnection()->dropIfExists($this->helpers->table($entity));
    }

    /**
     * v_blobs — the content-addressable, immutable payload (dedup + GC).
     * Gated on 'blobs'. storage_key is scope-qualified and the dedup-unique
     * index spans the scope column so two scopes never share one physical row.
     */
    private function defineBlobs(Blueprint $table, IdStrategy $ids): void
    {
        $ids->key(table: $table);
        $this->helpers->tenant(table: $table);
        // The opaque storage the blob deduplicates within under dedup_scope 'drive': no foreign key, media
        // knows no drive table.
        $ids->reference(table: $table, column: 'storage_id', nullable: true);

        $table->string('hash_algo', 16)->default('sha256');
        $table->char('sha256', 64);
        $table->bigInteger('size_bytes')->index();
        $table->string('disk', 64)->default('default');

        // Scope-qualified storage_key: "<scope>/ab/cd/<sha256>". A
        // scope-free path under per-scope dedup would let one GC delete another
        // scope's live bytes. BlobScope bounds canonical keys below 255 bytes;
        // VARCHAR keeps the full-value UNIQUE portable to MySQL without a lossy
        // prefix index or a hash surrogate.
        $this->exactKeyColumn($table, 'storage_key', 255);

        // Blob state machine (logic is; the columns exist now): pending →
        // committed → tombstoned → deleting → deleted. No standalone index on
        // status: it is a strict column-prefix of the
        // (status, ref_count, delete_after_at) GC index below, so it never wins
        // over it and only pays extra write cost.
        $table->string('status', 12)->default('pending');
        $table->bigInteger('ref_count')->default(0);
        $table->string('dedup_scope', 8)->default('tenant');
        $table->timestamp('quarantined_at')->nullable();
        // The integrity scrub: when the bytes were last verified, and since when they are known to be wrong.
        // Media's own state, apart from the drive's scan quarantine.
        $table->timestamp('integrity_checked_at')->nullable();
        $table->timestamp('integrity_failed_at')->nullable();
        $table->string('storage_version', 1024)->nullable();
        $table->string('etag', 64)->nullable();
        $table->string('md5', 64)->nullable();
        $table->string('crc32c', 64)->nullable();
        $table->boolean('chunked')->default(false);
        $ids->reference(table: $table, column: 'encryption_key_id', nullable: true);
        $table->text('wrapped_dek')->nullable();
        $table->timestamp('first_seen_at')->useCurrent();
        $table->timestamp('committed_at')->nullable();
        $table->timestamp('delete_after_at')->nullable();

        $this->exactKeyColumn($table, 'scope_key', 191);
        $name = $table->getTable();
        $table->unique(['scope_key', 'sha256'], $name.'_scope_sha_uniq');
        $table->unique('storage_key', $name.'_storage_key_uniq');

        // GC scan support: committed orphans past their grace deadline.
        $table->index(['status', 'ref_count', 'delete_after_at'], $name.'_gc_idx');
        // Scrub scan support: the least recently verified blobs first.
        $table->index('integrity_checked_at', $name.'_integrity_idx');
    }

    /** Scope identifiers and object keys are opaque: case, accents and trailing spaces are significant. */
    private function exactKeyColumn(Blueprint $table, string $name, int $length): void
    {
        $column = $table->string($name, $length);
        $connection = $this->helpers->dbConnection();
        if ($connection instanceof MySqlConnection && !$connection->isMaria()) {
            $column->charset('utf8mb4')->collation('utf8mb4_0900_bin');

            return;
        }
        $column->collation($connection->getDriverName() === 'pgsql' ? 'C' : 'BINARY');
    }

    /**
     * v_blob_references — the pins: the liveness truth of a blob. Every row is one opaque owner reference
     * (owner_type, e.g. `drive.revision_blob`, and a reference_key derived from the owner's row), written only
     * through BlobPins. The foreign key points from the pin to the blob and restricts its deletion; media never
     * references a table of an owner.
     */
    private function defineBlobReferences(Blueprint $table, IdStrategy $ids): void
    {
        $ids->key(table: $table);
        $ids->reference(table: $table, column: 'blob_id');
        $table->string('owner_type', 64);
        $table->string('reference_key', 191);
        $table->timestamp('created_at')->useCurrent();

        $name = $table->getTable();
        $table->unique(['blob_id', 'owner_type', 'reference_key'], $name.'_pin_uniq');
        $table->index(['owner_type', 'reference_key'], $name.'_owner_idx');

        $table->foreign('blob_id', $name.'_blob_fk')
            ->references('id')
            ->on($this->helpers->table('blobs'))
            ->restrictOnDelete();
    }

    /**
     * v_media_attachments — polymorphic zero-copy links from any host Eloquent model to CAS blobs,
     * grouped by named collection slot and ordered by sort_order. Liveness is enforced by BlobPins
     * (owner_type `media.attachment`) in the same transaction plus RESTRICT FK to v_blobs.
     */
    private function defineMediaAttachments(Blueprint $table, IdStrategy $ids): void
    {
        $ids->key(table: $table);
        $this->helpers->tenant(table: $table);

        $table->string('model_type', 191);
        HostKeyColumns::add(table: $table, column: 'model_id', nullable: false, index: false);
        $table->string('collection', 64)->default('default');
        $ids->reference(table: $table, column: 'blob_id');

        $table->string('name', 255);
        $table->string('file_name', 255);
        $table->string('mime_type', 127);
        $table->bigInteger('size_bytes');
        $table->unsignedInteger('width')->nullable();
        $table->unsignedInteger('height')->nullable();
        $table->decimal('focal_x', 5, 4)->nullable();
        $table->decimal('focal_y', 5, 4)->nullable();
        $table->unsignedInteger('sort_order')->default(0);
        $table->json('custom_properties')->nullable();
        $table->timestamps();

        $name = $table->getTable();
        $table->index(['model_type', 'model_id', 'collection', 'sort_order'], $name.'_slot_idx');
        $table->index('blob_id', $name.'_blob_idx');
        $table->index(['tenant_id', 'created_at'], $name.'_tenant_created_idx');

        $table->foreign('blob_id', $name.'_blob_fk')
            ->references('id')
            ->on($this->helpers->table('blobs'))
            ->restrictOnDelete();
    }

    /**
     * v_media_conversions — materialized derived variants stored as CAS blobs and pinned under
     * owner_type `media.conversion`. spec_hash includes scope, source digest, conversion parameters,
     * and focal point so identical variants across attachments within the same scope share one blob.
     */
    private function defineMediaConversions(Blueprint $table, IdStrategy $ids): void
    {
        $ids->key(table: $table);
        $ids->reference(table: $table, column: 'attachment_id');
        $ids->reference(table: $table, column: 'blob_id');

        $table->string('conversion', 64);
        $table->char('spec_hash', 64);
        $table->string('mime_type', 127);
        $table->bigInteger('size_bytes');
        $table->unsignedInteger('width')->nullable();
        $table->unsignedInteger('height')->nullable();
        $table->timestamps();

        $name = $table->getTable();
        $table->unique(['attachment_id', 'conversion'], $name.'_attachment_conv_uniq');
        $table->index('blob_id', $name.'_blob_idx');
        $table->index('spec_hash', $name.'_spec_idx');

        $table->foreign('attachment_id', $name.'_attachment_fk')
            ->references('id')
            ->on($this->helpers->table('media_attachments'))
            ->cascadeOnDelete();

        $table->foreign('blob_id', $name.'_blob_fk')
            ->references('id')
            ->on($this->helpers->table('blobs'))
            ->restrictOnDelete();
    }
}
