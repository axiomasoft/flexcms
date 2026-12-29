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
        $table = 'sys_audit_log';

        $this->create($table, function (Blueprint $table): void {
            $table->uuid('id');
            $table->primary(['id'], 'sys_audit_log_pk');
            $table->timestampTz('occurred_at', precision: 6)->useCurrent();
            $table->string('actor_type', 16);
            $table->string('actor_kind', 32)->default('staff');
            $table->uuid('actor_id')->nullable();
            $table->string('agent_client_id', 128)->nullable();
            $table->uuid('delegating_user_id')->nullable();
            $table->uuid('workspace_id')->nullable();
            $table->string('entity_type', 64)->nullable();
            $table->uuid('entity_id')->nullable();
            $table->string('action', 64);
            $table->jsonb('changes')->nullable();
            $table->jsonb('context')->default('{}');
            $table->timestampTz('created_at', precision: 6)->useCurrent();
        });

        // A sequence keeps keyset pagination independent of wall-clock ordering.
        DB::statement("ALTER TABLE {$table} ADD COLUMN seq bigserial");

        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT sys_audit_log_actor_ck CHECK (actor_type IN ('user','agent','ai_agent','api_key','system','support'))");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT sys_audit_log_actor_kind_ck CHECK (actor_kind IN ('staff','customer','guest','api_key','service','ai_agent','system','support'))");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT sys_audit_log_ai_dual_identity_ck CHECK ((actor_kind = 'ai_agent') = (agent_client_id IS NOT NULL AND delegating_user_id IS NOT NULL))");
        DB::statement("CREATE INDEX sys_audit_log_seq_ix ON {$table} (seq)");
        DB::statement("CREATE INDEX sys_audit_log_entity_ix ON {$table} (entity_type, entity_id, occurred_at DESC)");
        DB::statement("CREATE INDEX sys_audit_log_actor_ix ON {$table} (actor_type, actor_id, occurred_at DESC)");
        DB::statement("CREATE INDEX sys_audit_log_workspace_ix ON {$table} (workspace_id, occurred_at DESC)");
        DB::statement("CREATE INDEX sys_audit_log_occurred_brin_ix ON {$table} USING BRIN (occurred_at)");
    }

    public function down(): void
    {
        $this->drop('sys_audit_log');
    }
};
