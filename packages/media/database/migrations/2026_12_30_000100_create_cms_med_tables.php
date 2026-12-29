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
            throw new LogicException('flexcms_media_requires_pgsql');
        }

        $this->create('cms_med_presets', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->string('preset_key', 64)->collation('C');
            $table->integer('width');
            $table->integer('height')->nullable();
            $table->string('fit', 16)->default('cover');
            $table->jsonb('formats')->default('["webp","jpeg"]');
            $table->smallInteger('quality')->default(82);
            $table->char('spec_hash', 16);
            $table->primary(['installation_id', 'site_id', 'preset_key'], 'cms_med_presets_pk');
        });
        $this->check(
            'cms_med_presets',
            'ck',
            'width BETWEEN 16 AND 4096 '
            .'AND (height IS NULL OR height BETWEEN 16 AND 4096) '
            ."AND fit IN ('cover', 'contain', 'scale') "
            .'AND quality BETWEEN 30 AND 95',
        );

        $this->create('cms_med_placements', function (Blueprint $table): void {
            $table->uuid('id');
            $table->primary(['id'], 'cms_med_placements_pk');
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->uuid('file_id');
            $table->bigInteger('file_version');
            $table->string('owner_kind', 32)->collation('C');
            $table->string('owner_id', 191)->collation('C');
            $table->string('slot_key', 128)->collation('C');
            $table->string('visibility', 16);
            $table->timestampTz('first_published_at', 6)->nullable();
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->timestampTz('created_at', 6);
            $table->unique(
                ['installation_id', 'site_id', 'owner_kind', 'owner_id', 'slot_key', 'file_id'],
                'cms_med_placements_uq',
            );
            $table->index(['installation_id', 'site_id', 'file_id'], 'cms_med_placements_file_ix');
        });
        $this->check(
            'cms_med_placements',
            'ck',
            "visibility IN ('public', 'protected', 'private') AND file_version > 0",
        );
    }

    public function down(): void
    {
        $this->drop('cms_med_placements');
        $this->drop('cms_med_presets');
    }
};
