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
        $this->create('cht_site_spaces', function (Blueprint $table): void {
            $table->uuid('id')->primary('cht_site_spaces_pk');
            $table->uuid('installation_id');
            $table->string('account_id', 128)->collation('C');
            $table->uuid('site_id');
            $table->string('space_key', 64)->collation('C');
            $table->string('chatom_space_id', 128)->collation('C');
            $table->string('subject_type', 64)->collation('C')->default('');
            $table->string('subject_id', 128)->collation('C')->default('');
            $table->string('status', 16)->default('active');
            $table->timestampTz('created_at', 6);
            $table->timestampTz('updated_at', 6);

            $table->unique(
                ['installation_id', 'site_id', 'subject_type', 'subject_id'],
                'cht_site_spaces_subject_uq',
            );
            $table->index(
                ['installation_id', 'account_id', 'site_id'],
                'cht_site_spaces_tenant_ix',
            );
        });

        DB::statement(<<<'SQL'
            ALTER TABLE cht_site_spaces
            ADD CONSTRAINT cht_site_spaces_ck CHECK (status IN ('active', 'archived') AND chatom_space_id <> '')
            SQL);
    }

    public function down(): void
    {
        $this->dropIfExists('cht_site_spaces');
    }
};
