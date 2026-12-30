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
        $this->create('xfer_rows', function (Blueprint $table): void {
            $table->uuid('id');
            $table->primary(['id'], 'xfer_rows_pk');
            $table->uuid('job_id');
            $table->decimal('ordinal', total: 20, places: 0);
            $table->char('external_identity_hash', 64);
            $table->char('operation_key', 64);
            $table->char('payload_hash', 64);
            $table->string('result', 24);
            $table->jsonb('error')->nullable();
            $table->jsonb('request')->nullable();
            $table->string('provider_task', 255)->nullable();
            $table->decimal('epoch', total: 20, places: 0);
            $table->unique(['job_id', 'ordinal'], 'xfer_rows_job_id_ordinal_uq');
            $table->foreign('job_id', 'xfer_rows_job_id_fk')->references('id')->on('xfer_jobs')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['xfer_outbox', 'xfer_refs', 'xfer_rows', 'xfer_jobs'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new LogicException('Transfer tables require an approved retention and restore receipt before removal.');
            }
        }

        $this->drop('xfer_rows');
    }
};
