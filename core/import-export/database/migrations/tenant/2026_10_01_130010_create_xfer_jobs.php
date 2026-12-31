<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
        $this->create('xfer_jobs', function (Blueprint $table): void {
            $table->uuid('id');
            $table->primary(['id'], 'xfer_jobs_pk');
            $table->uuid('scope_id')->nullable();
            $table->string('field_visibility_profile', 64)->default('internal');
            $table->jsonb('source_manifest');
            $table->char('source_hash', 64);
            $table->jsonb('mapping_snapshot');
            $table->char('mapping_hash', 64);
            $table->char('schema_hash', 64);
            $table->char('restore_epoch', 64);
            $table->string('mode', 24);
            $table->string('state', 24);
            $table->decimal('checkpoint_seq', total: 20, places: 0)->default(0);
            $table->jsonb('cursor');
            $table->jsonb('stats');
            $table->decimal('claim_epoch', total: 20, places: 0)->default(0);
            $table->timestampsTz();
            $table->index(['state', 'updated_at'], 'xfer_jobs_state_updated_at_ix');
        });
    }

    public function down(): void
    {
        foreach (['xfer_outbox', 'xfer_refs', 'xfer_rows', 'xfer_jobs'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new LogicException('Transfer tables require an approved retention and restore receipt before removal.');
            }
        }

        $this->drop('xfer_jobs');
    }
};
