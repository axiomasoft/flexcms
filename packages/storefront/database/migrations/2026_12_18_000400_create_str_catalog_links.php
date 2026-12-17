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
        $this->create('str_catalog_links', function (Blueprint $t): void {
            $t->uuid('installation_id');
            $t->uuid('site_id');
            $t->uuid('channel_id');
            $t->string('alias', 64);
            $t->string('sellable', 191);
            $t->uuid('item_id');
            $t->primary(['installation_id', 'site_id', 'channel_id', 'alias'], 'str_catalog_links_pk');
        });
        $this->create('str_catalog_requests', function (Blueprint $t): void {
            $t->uuid('installation_id');
            $t->uuid('site_id');
            $t->uuid('channel_id');
            $t->uuid('subject_id');
            $t->uuid('request_id');
            $t->string('fingerprint', 64);
            $t->primary(['installation_id', 'site_id', 'channel_id', 'subject_id', 'request_id'], 'str_catalog_requests_pk');
        });
    }
};
