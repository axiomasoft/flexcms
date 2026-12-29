<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Packman\Schema\Laravel\PackmanMigration;

return new class extends PackmanMigration
{
    protected function hasTables(): bool
    {
        return false;
    }

    public function up(): void
    {
        $this->create('str_catalog_links', function (Blueprint $t): void {
            $t->uuid('installation_id');
            $t->uuid('site_id');
            $t->uuid('channel_id');
            $t->string('alias', 64)->collation('C');
            $t->string('sellable', 191)->collation('C');
            $t->uuid('item_id');
            $t->primary(['installation_id', 'site_id', 'channel_id', 'alias'], 'str_catalog_links_pk');
        });
        $this->create('str_catalog_requests', function (Blueprint $t): void {
            $t->uuid('installation_id');
            $t->uuid('site_id');
            $t->uuid('channel_id');
            $t->uuid('subject_id');
            $t->uuid('request_id');
            $t->char('fingerprint', 64);
            $t->primary(['installation_id', 'site_id', 'channel_id', 'subject_id', 'request_id'], 'str_catalog_requests_pk');
        });
        DB::statement('ALTER TABLE str_catalog_links ALTER COLUMN alias TYPE varchar(64) COLLATE "C", ALTER COLUMN sellable TYPE varchar(191) COLLATE "C"');
    }

    public function down(): void
    {
        $this->dropIfExists('str_catalog_requests');
        $this->dropIfExists('str_catalog_links');
    }
};
