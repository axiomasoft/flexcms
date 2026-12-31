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
        $db = $this->db();
        if ($db->getDriverName() !== 'pgsql') {
            throw new LogicException('flexcms_bundle_requires_pgsql');
        }

        $this->create('bnd_jobs', function (Blueprint $table): void {
            $table->uuid('job_id');
            $table->primary(['job_id'], 'bnd_jobs_pk');
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->string('direction', 16)->collation('C');
            $table->char('bundle_sha256', 64)->collation('C')->nullable();
            $table->string('status', 24)->collation('C');
            $table->jsonb('report')->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('clock_timestamp()'));
            $table->timestampTz('finished_at', 6)->nullable();
        });
        $this->check('bnd_jobs', 'dir_ck', "(direction IN ('export', 'import')) IS TRUE");
        $this->check('bnd_jobs', 'status_ck', "(status IN ('queued', 'running', 'completed', 'failed')) IS TRUE");

        $this->create('bnd_cursors', function (Blueprint $table): void {
            $table->uuid('job_id');
            $table->string('section', 32)->collation('C');
            $table->string('cursor_key', 256)->collation('C');
            $table->timestampTz('updated_at', 6)->default(DB::raw('clock_timestamp()'));
            $table->primary(['job_id', 'section'], 'bnd_cursors_pk');
            $table->foreign(['job_id'], 'bnd_cursors_job_fk')
                ->references(['job_id'])
                ->on('bnd_jobs')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        $this->drop('bnd_cursors');
        $this->drop('bnd_jobs');
    }
};
