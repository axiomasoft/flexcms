<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Packman\Schema\Laravel\PackmanMigration;

return new class extends PackmanMigration
{
    protected function hasTables(): bool
    {
        return false;
    }

    public function up(): void
    {
        $db = $this->db();
        $isPg = $db->getDriverName() === 'pgsql';

        if ($isPg) {
            $db->statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        }

        $this->create('med_folders', function (Blueprint $table) use ($isPg): void {
            $table->uuid('id');
            $table->primary(['id'], 'med_folders_pk');
            $table->uuid('installation_id');
            $scopeType = $table->string('scope_type', 32);
            if ($isPg) {
                $scopeType->collation('C');
            }
            $table->uuid('scope_id');
            $table->uuid('parent_id')->nullable();
            $table->string('name', 160);
            $path = $table->text('path');
            if ($isPg) {
                $path->collation('C');
            }
            $table->string('default_visibility', 16)->default('public');
            $table->timestampTz('created_at', 6);
            $table->timestampTz('updated_at', 6);
            $table->foreign('parent_id', 'med_folders_parent_fk')
                ->references('id')
                ->on('med_folders')
                ->restrictOnDelete();
            $table->unique(['installation_id', 'scope_type', 'scope_id', 'path'], 'med_folders_path_uq');
        });
        if ($isPg) {
            $this->check('med_folders', 'ck', "default_visibility IN ('public', 'protected', 'private')");
        }

        Schema::table('med_files', function (Blueprint $table) use ($isPg): void {
            $table->uuid('installation_id')->nullable();
            $scopeType = $table->string('scope_type', 32)->nullable();
            if ($isPg) {
                $scopeType->collation('C');
            }
            $table->uuid('scope_id')->nullable();
            $table->uuid('folder_id')->nullable();
            $shortId = $table->string('short_id', 22)->nullable();
            if ($isPg) {
                $shortId->collation('C');
            }
            $slug = $table->string('slug', 160)->nullable();
            if ($isPg) {
                $slug->collation('C');
            }
            $table->integer('width')->nullable();
            $table->integer('height')->nullable();
            $table->decimal('focal_x', 5, 4)->default(0.5000);
            $table->decimal('focal_y', 5, 4)->default(0.5000);
            $table->string('visibility', 16)->default('public');
            $table->string('status', 16)->default('active');
            $table->string('alt_default', 500)->default('');
            $table->string('title', 255)->default('');
            $table->uuid('uploaded_by')->nullable();
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->foreign('folder_id', 'med_files_folder_fk')
                ->references('id')
                ->on('med_folders')
                ->restrictOnDelete();
        });

        if ($isPg) {
            $files = $db->getQueryGrammar()->wrapTable('med_files');
            $db->statement("ALTER TABLE {$files} ADD COLUMN IF NOT EXISTS search_tsv tsvector NULL");
            $db->statement("CREATE UNIQUE INDEX IF NOT EXISTS med_files_short_uq ON {$files} (installation_id, scope_id, short_id) WHERE installation_id IS NOT NULL AND scope_id IS NOT NULL AND short_id IS NOT NULL");
            $db->statement("CREATE UNIQUE INDEX IF NOT EXISTS med_files_scope_request_uq ON {$files} (installation_id, scope_type, scope_id, request_key) WHERE installation_id IS NOT NULL AND scope_type IS NOT NULL AND scope_id IS NOT NULL");
            $db->statement("CREATE INDEX IF NOT EXISTS med_files_search_gin ON {$files} USING gin (search_tsv)");
            $db->statement("CREATE INDEX IF NOT EXISTS med_files_title_trgm ON {$files} USING gin (title gin_trgm_ops)");
            $db->statement("CREATE INDEX IF NOT EXISTS med_files_scope_folder_ix ON {$files} (installation_id, scope_id, folder_id) WHERE deleted_at IS NULL");
            $this->check(
                'med_files',
                'dam_ck',
                "visibility IN ('public', 'protected', 'private') "
                ."AND status IN ('uploading', 'scanning', 'active', 'quarantined', 'revoked') "
                .'AND focal_x BETWEEN 0 AND 1 AND focal_y BETWEEN 0 AND 1 '
                ."AND size_bytes >= 0 AND sha256 ~ '^[0-9a-f]{64}$'",
            );
        }

        $this->create('med_tags', function (Blueprint $table) use ($isPg): void {
            $table->uuid('id');
            $table->primary(['id'], 'med_tags_pk');
            $table->uuid('installation_id');
            $table->uuid('scope_id');
            $slug = $table->string('slug', 64);
            if ($isPg) {
                $slug->collation('C');
            }
            $table->string('label', 120);
            $table->unique(['installation_id', 'scope_id', 'slug'], 'med_tags_uq');
        });

        $this->create('med_file_tags', function (Blueprint $table): void {
            $table->uuid('file_id');
            $table->uuid('tag_id');
            $table->primary(['file_id', 'tag_id'], 'med_file_tags_pk');
            $table->foreign('file_id', 'med_file_tags_file_fk')
                ->references('id')
                ->on('med_files')
                ->cascadeOnDelete();
            $table->foreign('tag_id', 'med_file_tags_tag_fk')
                ->references('id')
                ->on('med_tags')
                ->cascadeOnDelete();
        });

        $this->create('med_tombstones', function (Blueprint $table) use ($isPg): void {
            $table->uuid('id');
            $table->primary(['id'], 'med_tombstones_pk');
            $table->uuid('installation_id');
            $scopeType = $table->string('scope_type', 32);
            if ($isPg) {
                $scopeType->collation('C');
            }
            $table->uuid('scope_id');
            $table->uuid('file_id');
            $table->bigInteger('file_version')->nullable();
            $table->string('reason', 64);
            $table->char('restore_epoch', 64);
            $table->uuid('revoked_by')->nullable();
            $table->timestampTz('revoked_at', 6);
            $table->timestampTz('replayed_at', 6)->nullable();
            $table->unique(['installation_id', 'scope_type', 'scope_id', 'file_id'], 'med_tombstones_uq');
            $table->index(['installation_id', 'restore_epoch', 'revoked_at'], 'med_tombstones_epoch_ix');
        });
        if ($isPg) {
            $this->check('med_tombstones', 'ck', "restore_epoch ~ '^[0-9a-f]{64}$' AND reason <> ''");
        }

        Schema::table('med_relations', function (Blueprint $table): void {
            $table->uuid('scope_id')->nullable();
        });

        Schema::table('med_operations', function (Blueprint $table): void {
            $table->uuid('scope_id')->nullable();
        });

        Schema::table('med_conversions', function (Blueprint $table): void {
            $table->uuid('scope_id')->nullable();
            $table->char('focal_hash', 16)->default('0000000000000000');
        });

        if ($isPg) {
            $conversions = $db->getQueryGrammar()->wrapTable('med_conversions');
            $db->statement("CREATE UNIQUE INDEX IF NOT EXISTS med_conversions_scope_focal_uq ON {$conversions} (scope_id, file_id, source_version, profile_key, focal_hash) WHERE scope_id IS NOT NULL");
        }
    }

    public function down(): void
    {
        $this->drop('med_tombstones');
        $this->drop('med_file_tags');
        $this->drop('med_tags');
        $this->drop('med_folders');
    }
};
