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
            throw new LogicException('flexcms_seo_requires_pgsql');
        }

        $this->create('seo_meta_revisions', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->string('entity_type', 64)->collation('C');
            $table->uuid('entity_id');
            $table->string('locale', 16)->collation('C');
            $table->bigInteger('revision')->nullable();
            $table->string('meta_title', 200)->nullable();
            $table->text('meta_description')->nullable();
            $table->string('canonical_url', 512)->nullable();
            $table->uuid('og_image_id')->nullable();
            $table->string('robots', 64)->collation('C')->nullable();
            $table->bigInteger('version')->default(1);
            $table->timestampTz('updated_at', 6)->useCurrent();
        });

        $this->check('seo_meta_revisions', 'entity_ck', "(entity_type <> 'content.document') IS TRUE");
        $this->check('seo_meta_revisions', 'rev_ck', '(revision IS NULL OR revision >= 1) IS TRUE');

        $db->statement(
            'CREATE UNIQUE INDEX seo_meta_revisions_pub_uq '
            .'ON seo_meta_revisions (installation_id, site_id, entity_type, entity_id, locale, revision) '
            .'WHERE revision IS NOT NULL',
        );
        $db->statement(
            'CREATE UNIQUE INDEX seo_meta_revisions_draft_uq '
            .'ON seo_meta_revisions (installation_id, site_id, entity_type, entity_id, locale) '
            .'WHERE revision IS NULL',
        );
    }

    public function down(): void
    {
        $this->drop('seo_meta_revisions');
    }
};
