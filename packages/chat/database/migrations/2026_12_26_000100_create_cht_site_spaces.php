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
        $this->create('cht_site_spaces', static function (Blueprint $table): void {
            $table->uuid('id');
            $table->uuid('installation_id');
            $table->uuid('account_id');
            $table->uuid('site_id');
            $table->string('space_key', 64);
            $table->string('chatom_space_id', 64);
            $table->string('subject_type', 64)->default('');
            $table->string('subject_id', 128)->default('');
            $table->string('status', 32)->default('active');
            $table->timestampTz('created_at', 6);
            $table->timestampTz('updated_at', 6);
            $table->primary(['id'], 'cht_site_spaces_pk');
            $table->unique(['installation_id', 'site_id', 'subject_type', 'subject_id'], 'cht_site_spaces_subject_uq');
            $table->index(['installation_id', 'account_id', 'site_id'], 'cht_site_spaces_tenant_idx');
        });
    }

    public function down(): void
    {
        $this->drop('cht_site_spaces');
    }
};
