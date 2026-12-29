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
            throw new LogicException('flexcms_migrate_requires_pgsql');
        }

        $this->create('mig_jobs', function (Blueprint $table): void {
            $table->uuid('id');
            $table->primary(['id'], 'mig_jobs_pk');
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->string('source_kind', 32)->collation('C');
            $table->string('direction', 16);
            $table->string('status', 16);
            $table->char('bundle_digest', 64)->nullable();
            $table->jsonb('stats_json')->default('{}');
            $table->string('error_code', 64)->nullable();
            $table->uuid('started_by');
            $table->timestampTz('created_at', 6);
            $table->timestampTz('finished_at', 6)->nullable();
        });
        $this->check(
            'mig_jobs',
            'ck',
            "source_kind IN ('site_bundle_v2', 'wordpress_wxr', 'bitrix', 'commerceml_1c') "
            ."AND direction IN ('import', 'export') "
            ."AND status IN ('pending', 'running', 'completed', 'failed', 'cancelled')",
        );

        $this->create('mig_cursors', function (Blueprint $table): void {
            $table->uuid('job_id');
            $table->string('entity_kind', 64)->collation('C');
            $table->string('external_id', 191)->collation('C');
            $table->string('local_id', 191)->collation('C');
            $table->char('payload_hash', 64);
            $table->timestampTz('migrated_at', 6);
            $table->primary(['job_id', 'entity_kind', 'external_id'], 'mig_cursors_pk');
            $table->foreign(['job_id'], 'mig_cursors_job_fk')
                ->references(['id'])
                ->on('mig_jobs')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        $this->drop('mig_cursors');
        $this->drop('mig_jobs');
    }
};
