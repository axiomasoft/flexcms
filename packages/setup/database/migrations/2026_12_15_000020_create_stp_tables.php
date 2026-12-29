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
            throw new LogicException('setup_requires_pgsql');
        }

        $this->create('stp_steps', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('operation_id');
            $table->string('step', 96)->collation('C');
            $table->uuid('site_id')->nullable();
            $table->char('input_hash', 64);
            $table->integer('attempt');
            $table->string('stage', 16);
            $table->char('postcondition_digest', 64)->nullable();
            $table->jsonb('result_refs')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestampTz('updated_at', 6);
            $table->primary(['installation_id', 'operation_id', 'step'], 'stp_steps_pk');
        });
        $this->check(
            'stp_steps',
            'ck',
            "attempt > 0 AND btrim(step) <> '' AND input_hash ~ '^[0-9a-f]{64}$' "
            ."AND stage IN ('pending', 'running', 'done', 'failed') "
            ."AND ((stage = 'done') = (postcondition_digest IS NOT NULL AND result_refs IS NOT NULL))",
        );
        $db->statement("CREATE INDEX stp_steps_open_ix ON stp_steps (installation_id, operation_id) WHERE stage <> 'done'");
    }
};
