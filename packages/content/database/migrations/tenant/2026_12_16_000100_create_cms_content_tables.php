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
        $this->create('cms_nodes', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->string('node_id', 96)->collation('C');
            $table->string('kind', 16);
            $table->primary(['installation_id', 'site_id', 'node_id'], 'cms_nodes_pk');
        });
        $this->check('cms_nodes', 'kind', "node_id <> '' AND kind IN ('page','section','menu')");

        $this->create('cms_revisions', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->string('node_id', 96)->collation('C');
            $table->string('locale', 16);
            $table->bigInteger('revision');
            $table->smallInteger('format');
            $table->integer('schema_version');
            $table->jsonb('document');
            $table->uuid('author_id');
            $table->string('source', 96);
            $table->string('document_hash', 64);
            $table->timestampTz('created_at', 6);
            $table->primary(['installation_id', 'site_id', 'node_id', 'locale', 'revision'], 'cms_revisions_pk');
            $table->foreign(['installation_id', 'site_id', 'node_id'], 'cms_revisions_node_fk')
                ->references(['installation_id', 'site_id', 'node_id'])
                ->on('cms_nodes')
                ->restrictOnDelete();
        });
        $this->check(
            'cms_revisions',
            'metadata',
            "locale <> '' AND revision > 0 AND format > 0 AND schema_version > 0 AND source <> '' AND document_hash ~ '^[0-9a-f]{64}$'",
        );
        $this->check(
            'cms_revisions',
            'envelope',
            "jsonb_typeof(document) = 'object' AND document @> jsonb_build_object('nodeId', node_id, 'locale', locale, 'format', format, 'schemaVersion', schema_version)",
        );

        $this->create('cms_drafts', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->string('node_id', 96)->collation('C');
            $table->string('locale', 16);
            $table->bigInteger('base_revision')->nullable();
            $table->bigInteger('version');
            $table->jsonb('document');
            $table->uuid('author_id');
            $table->string('operation_key', 128);
            $table->string('input_hash', 64);
            $table->timestampTz('updated_at', 6);
            $table->primary(['installation_id', 'site_id', 'node_id', 'locale'], 'cms_drafts_pk');
            $table->foreign(['installation_id', 'site_id', 'node_id'], 'cms_drafts_node_fk')
                ->references(['installation_id', 'site_id', 'node_id'])
                ->on('cms_nodes')
                ->restrictOnDelete();
            $table->foreign(['installation_id', 'site_id', 'node_id', 'locale', 'base_revision'], 'cms_drafts_base_fk')
                ->references(['installation_id', 'site_id', 'node_id', 'locale', 'revision'])
                ->on('cms_revisions')
                ->restrictOnDelete();
        });
        $this->check(
            'cms_drafts',
            'content',
            "version > 0 AND locale <> '' AND operation_key <> '' AND input_hash ~ '^[0-9a-f]{64}$' AND jsonb_typeof(document) = 'object' AND document @> jsonb_build_object('nodeId', node_id, 'locale', locale)",
        );

        $this->create('cms_references', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->string('node_id', 96)->collation('C');
            $table->string('locale', 16);
            $table->bigInteger('revision');
            $table->integer('ordinal');
            $table->string('kind', 32);
            $table->string('target', 191)->collation('C');
            $table->jsonb('location');
            $table->string('field_id', 128);
            $table->primary(['installation_id', 'site_id', 'node_id', 'locale', 'revision', 'ordinal'], 'cms_references_pk');
            $table->foreign(['installation_id', 'site_id', 'node_id', 'locale', 'revision'], 'cms_references_revision_fk')
                ->references(['installation_id', 'site_id', 'node_id', 'locale', 'revision'])
                ->on('cms_revisions')
                ->restrictOnDelete();
            $table->index(
                ['installation_id', 'site_id', 'kind', 'target', 'locale', 'node_id', 'revision'],
                'cms_references_incoming_ix',
            );
        });
        $this->check(
            'cms_references',
            'location',
            "ordinal > 0 AND kind <> '' AND target <> '' AND jsonb_typeof(location) = 'object' AND field_id <> ''",
        );
    }
};
