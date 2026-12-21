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

    private function owner(Blueprint $table): void
    {
        $table->uuid('installation_id');
        $table->uuid('site_id');
        $table->uuid('file_ref');
        $table->bigInteger('source_version');
        $table->string('sha256', 64);
        $table->timestampTz('revoked_at', 6)->nullable();
        $table->string('change_id', 128)->nullable();
        $table->bigInteger('journal_position')->nullable();
    }

    public function up(): void
    {
        $scope = ['installation_id', 'site_id'];
        $source = [...$scope, 'file_ref', 'source_version'];
        $this->create('mga_sources', function (Blueprint $table) use ($scope, $source) {
            $this->owner($table);
            $table->uuid('subject_id');
            $table->string('request_key', 64);
            $table->string('input_hash', 64);
            $table->string('purpose', 64);
            $table->boolean('publish_allowed')->default(false);
            $table->string('conversion_ref', 128)->nullable();
            $table->primary([...$scope, 'file_ref'], 'mga_sources_pk');
            $table->unique(['installation_id', 'file_ref'], 'mga_sources_file_uq');
            $table->unique([...$scope, 'subject_id', 'request_key'], 'mga_sources_request_uq');
            $table->unique($source, 'mga_sources_version_uq');
        });
        $this->check('mga_sources', 'valid', "source_version = 1 AND purpose = 'attachment'
            AND request_key ~ '^[0-9a-f]{64}$' AND input_hash ~ '^[0-9a-f]{64}$'
            AND (NOT publish_allowed OR (revoked_at IS NULL AND conversion_ref IS NOT NULL))");

        $this->create('mga_grants', function (Blueprint $table) use ($scope, $source) {
            $this->owner($table);
            $table->uuid('grant_id');
            $table->integer('version');
            $table->string('locale', 16);
            $table->uuid('consumer');
            $table->string('location_hash', 64);
            $table->string('use_id', 128);
            $table->string('profile', 128);
            $table->string('conversion_ref', 128);
            $table->string('blob_ref', 128);
            $table->string('mime_type', 32);
            $table->bigInteger('size_bytes');
            $table->integer('width');
            $table->integer('height');
            $table->timestampTz('prepared_at', 6);
            $table->timestampTz('first_published_at', 6)->nullable();
            $table->timestampTz('released_at', 6)->nullable();
            $table->primary([...$scope, 'grant_id'], 'mga_grants_pk');
            $table->unique(['grant_id'], 'mga_grants_grant_id_uq');
            $table->foreign($source, 'mga_grants_source_fk')->references($source)->on('mga_sources')->restrictOnDelete();
            $table->unique([...$scope, 'use_id', 'profile'], 'mga_grants_usage_uq');
            $table->index($source, 'mga_grants_source_ix');
            $table->index([...$scope, 'prepared_at', 'grant_id'], 'mga_grants_retained_ix');
        });
        $this->check('mga_grants', 'valid', "version > 0 AND locale <> '' AND use_id <> ''
            AND profile <> '' AND conversion_ref <> '' AND blob_ref <> ''
            AND mime_type IN ('image/jpeg','image/png') AND size_bytes BETWEEN 1 AND 2097152
            AND width BETWEEN 1 AND 960 AND height BETWEEN 1 AND 960
            AND (first_published_at IS NULL OR first_published_at >= prepared_at)
            AND (released_at IS NULL OR released_at >= prepared_at)");
        foreach (['mga_sources', 'mga_grants'] as $table) {
            $this->check($table, 'receipt', "sha256 ~ '^[0-9a-f]{64}$'
                AND ((revoked_at IS NULL AND change_id IS NULL AND journal_position IS NULL)
                OR (revoked_at IS NOT NULL AND change_id IS NOT NULL AND journal_position IS NOT NULL AND journal_position > 0))");
        }
    }
};
