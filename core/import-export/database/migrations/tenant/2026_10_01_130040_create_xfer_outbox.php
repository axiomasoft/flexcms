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
        $this->create('xfer_outbox', function (Blueprint $table): void {
            $table->uuid('id');
            $table->primary(['id'], 'xfer_outbox_pk');
            $table->uuid('job_id');
            $table->char('operation_key', 64)->unique('xfer_outbox_operation_key_uq');
            $table->char('payload_hash', 64);
            $table->jsonb('request');
            $table->string('state', 24);
            $table->decimal('claim_epoch', total: 20, places: 0)->default(0);
            $table->string('provider_task', 255)->nullable();
            $table->timestampTz('dedup_deadline')->nullable();
            $table->timestampsTz();
            $table->foreign('job_id', 'xfer_outbox_job_id_fk')->references('id')->on('xfer_jobs')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['xfer_outbox', 'xfer_refs', 'xfer_rows', 'xfer_jobs'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new LogicException('Transfer tables require an approved retention and restore receipt before removal.');
            }
        }

        $this->drop('xfer_outbox');
    }
};
