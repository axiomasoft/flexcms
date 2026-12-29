<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Packman\Schema\Laravel\PackmanMigration;

return new class extends PackmanMigration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE INDEX IF NOT EXISTS tenant_pg_resources_pending_claim_idx
            ON tenant_pg_resources (cluster_id, template_version, id)
            WHERE status = 'pending' AND deleted_at IS NULL AND signup_key IS NULL
            SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX IF NOT EXISTS tenant_pg_operations_resource_id_idx
            ON tenant_pg_operations (resource_id)
            SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX IF NOT EXISTS tenant_pg_operations_resource_incarnation_idx
            ON tenant_pg_operations (resource_ref, incarnation)
            SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX IF NOT EXISTS tenant_pg_lifecycle_ops_resource_kind_idx
            ON tenant_pg_lifecycle_operations (resource_ref, incarnation, kind, id)
            SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX IF NOT EXISTS tenant_pg_lifecycle_ops_inflight_idx
            ON tenant_pg_lifecycle_operations (status, resource_ref)
            WHERE status IN ('accepted', 'running', 'unknown')
            SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX IF NOT EXISTS tenant_pg_provision_attempts_inflight_idx
            ON tenant_pg_provision_attempts (status)
            WHERE status IN ('accepted', 'running', 'unknown')
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS tenant_pg_provision_attempts_inflight_idx');
        DB::statement('DROP INDEX IF EXISTS tenant_pg_lifecycle_ops_inflight_idx');
        DB::statement('DROP INDEX IF EXISTS tenant_pg_lifecycle_ops_resource_kind_idx');
        DB::statement('DROP INDEX IF EXISTS tenant_pg_operations_resource_incarnation_idx');
        DB::statement('DROP INDEX IF EXISTS tenant_pg_operations_resource_id_idx');
        DB::statement('DROP INDEX IF EXISTS tenant_pg_resources_pending_claim_idx');
    }
};
