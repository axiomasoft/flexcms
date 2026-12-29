<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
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
        if ($db->getDriverName() !== 'pgsql') {
            throw new LogicException('flexcms_content_requires_pgsql');
        }

        $this->create('cms_blueprints', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->string('handle', 64)->collation('C');
            $table->string('physical_table', 68)->collation('C');
            $table->integer('schema_version');
            $table->char('definition_hash', 64);
            $table->string('storage_mode', 16);
            $table->jsonb('definition_json');
            $table->timestampTz('compiled_at', 6);
            $table->primary(['installation_id', 'handle'], 'cms_blueprints_pk');
            $table->unique(['installation_id', 'physical_table'], 'cms_blueprints_table_uq');
        });
        $this->check(
            'cms_blueprints',
            'ck',
            "handle ~ '^[a-z][a-z0-9_]{0,62}$' "
            ."AND physical_table = 'ct_' || handle "
            ."AND storage_mode IN ('physical', 'document') "
            ."AND schema_version > 0 AND definition_hash ~ '^[0-9a-f]{64}$'",
        );

        $this->create('cms_documents', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->uuid('document_id');
            $table->string('handle', 96)->collation('C');
            $table->string('kind', 16);
            $table->string('blueprint_key', 64)->collation('C')->nullable();
            $table->uuid('parent_id')->nullable();
            $table->integer('sort_order')->default(0);
            $table->bigInteger('lock_version')->default(1);
            $table->timestampTz('created_at', 6);
            $table->timestampTz('updated_at', 6);
            $table->primary(['installation_id', 'site_id', 'document_id'], 'cms_documents_pk');
            $table->unique(['installation_id', 'site_id', 'handle'], 'cms_documents_handle_uq');
            $table->foreign(['installation_id', 'site_id', 'parent_id'], 'cms_documents_parent_fk')
                ->references(['installation_id', 'site_id', 'document_id'])
                ->on('cms_documents')
                ->restrictOnDelete();
        });
        $this->check(
            'cms_documents',
            'ck',
            "kind IN ('page', 'section', 'menu', 'global') AND handle <> '' AND lock_version > 0",
        );

        $this->create('cms_document_variants', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->uuid('document_id');
            $table->string('locale', 16)->collation('C');
            $table->string('slug', 191)->collation('C');
            $table->string('title', 255);
            $table->jsonb('seo_meta')->default('{}');
            $table->jsonb('custom_attrs')->default('{}');
            $table->string('status', 16)->default('draft');
            $table->timestampTz('updated_at', 6);
            $table->primary(['installation_id', 'site_id', 'document_id', 'locale'], 'cms_document_variants_pk');
            $table->foreign(['installation_id', 'site_id', 'document_id'], 'cms_document_variants_doc_fk')
                ->references(['installation_id', 'site_id', 'document_id'])
                ->on('cms_documents')
                ->restrictOnDelete();
        });
        $this->check(
            'cms_document_variants',
            'ck',
            "locale <> '' AND status IN ('draft', 'in_review', 'published', 'archived') "
            ."AND (jsonb_typeof(seo_meta) = 'object' AND jsonb_typeof(custom_attrs) = 'object') IS TRUE",
        );
        $db->statement('CREATE INDEX cms_document_variants_attrs_gin ON cms_document_variants USING gin (custom_attrs jsonb_path_ops)');

        $this->create('cms_revisions', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->uuid('document_id');
            $table->string('locale', 16)->collation('C');
            $table->bigInteger('revision');
            $table->smallInteger('format');
            $table->integer('schema_version');
            $table->jsonb('document');
            $table->uuid('author_id');
            $table->string('source', 96);
            $table->char('document_hash', 64);
            $table->timestampTz('created_at', 6);
            $table->primary(['installation_id', 'site_id', 'document_id', 'locale', 'revision'], 'cms_revisions_pk');
            $table->foreign(['installation_id', 'site_id', 'document_id', 'locale'], 'cms_revisions_variant_fk')
                ->references(['installation_id', 'site_id', 'document_id', 'locale'])
                ->on('cms_document_variants')
                ->restrictOnDelete();
        });
        $this->check(
            'cms_revisions',
            'ck',
            "revision > 0 AND format > 0 AND schema_version > 0 AND source <> '' "
            ."AND document_hash ~ '^[0-9a-f]{64}$' "
            ."AND (jsonb_typeof(document) = 'object' "
            ."AND document @> jsonb_build_object('documentId', document_id::text, 'locale', locale, 'format', format, 'schemaVersion', schema_version)) IS TRUE",
        );

        $this->create('cms_drafts', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->uuid('document_id');
            $table->string('locale', 16)->collation('C');
            $table->bigInteger('base_revision')->nullable();
            $table->bigInteger('version');
            $table->jsonb('document');
            $table->uuid('author_id');
            $table->string('operation_key', 128)->collation('C');
            $table->char('input_hash', 64);
            $table->timestampTz('updated_at', 6);
            $table->primary(['installation_id', 'site_id', 'document_id', 'locale'], 'cms_drafts_pk');
            $table->foreign(['installation_id', 'site_id', 'document_id', 'locale'], 'cms_drafts_variant_fk')
                ->references(['installation_id', 'site_id', 'document_id', 'locale'])
                ->on('cms_document_variants')
                ->restrictOnDelete();
            $table->foreign(['installation_id', 'site_id', 'document_id', 'locale', 'base_revision'], 'cms_drafts_base_fk')
                ->references(['installation_id', 'site_id', 'document_id', 'locale', 'revision'])
                ->on('cms_revisions')
                ->restrictOnDelete();
        });
        $this->check(
            'cms_drafts',
            'ck',
            "version > 0 AND operation_key <> '' AND input_hash ~ '^[0-9a-f]{64}$' "
            ."AND (jsonb_typeof(document) = 'object') IS TRUE",
        );

        $this->create('cms_references', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->uuid('document_id');
            $table->string('locale', 16)->collation('C');
            $table->bigInteger('revision');
            $table->integer('ordinal');
            $table->string('kind', 32)->collation('C');
            $table->string('target', 191)->collation('C');
            $table->jsonb('location');
            $table->string('field_id', 128)->collation('C');
            $table->primary(['installation_id', 'site_id', 'document_id', 'locale', 'revision', 'ordinal'], 'cms_references_pk');
            $table->foreign(['installation_id', 'site_id', 'document_id', 'locale', 'revision'], 'cms_references_rev_fk')
                ->references(['installation_id', 'site_id', 'document_id', 'locale', 'revision'])
                ->on('cms_revisions')
                ->restrictOnDelete();
            $table->index(
                ['installation_id', 'site_id', 'kind', 'target', 'locale', 'document_id', 'revision'],
                'cms_references_incoming_ix',
            );
        });
        $this->check(
            'cms_references',
            'ck',
            "ordinal > 0 AND kind <> '' AND target <> '' AND field_id <> '' "
            ."AND (jsonb_typeof(location) = 'object') IS TRUE",
        );
    }

    public function down(): void
    {
        $this->drop('cms_references');
        $this->drop('cms_drafts');
        $this->drop('cms_revisions');
        $this->drop('cms_document_variants');
        $this->drop('cms_documents');
        $this->drop('cms_blueprints');
    }
};
