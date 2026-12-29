<?php

declare(strict_types=1);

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
        DB::statement(<<<'SQL'
            CREATE TABLE sys_workflow_approvals (
                id                 uuid PRIMARY KEY,
                installation_id    uuid NOT NULL,
                scope_type         varchar(32) COLLATE "C" NOT NULL,
                scope_id           uuid NOT NULL,
                batch_key          varchar(128) COLLATE "C" NOT NULL,
                status             varchar(16) NOT NULL,
                requested_by       uuid NOT NULL,
                agent_client_id    varchar(128) NULL,
                decided_by         uuid NULL,
                elicitation_token  char(64) NULL,
                payload_hash       char(64) NOT NULL,
                items              jsonb NOT NULL,
                expires_at         timestamptz(6) NOT NULL,
                created_at         timestamptz(6) NOT NULL,
                decided_at         timestamptz(6) NULL,
                CONSTRAINT sys_workflow_approvals_ck CHECK (
                    status IN ('pending', 'approved', 'rejected', 'expired')
                    AND payload_hash ~ '^[0-9a-f]{64}$'
                    AND (jsonb_typeof(items) = 'array') IS TRUE
                    AND (status = 'pending' OR decided_at IS NOT NULL)
                )
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX sys_workflow_approvals_batch_uq
                ON sys_workflow_approvals (installation_id, scope_type, scope_id, batch_key)
            SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX sys_workflow_approvals_pending_ix
                ON sys_workflow_approvals (installation_id, scope_id, expires_at)
                WHERE status = 'pending'
            SQL);
    }

    public function down(): void
    {
        $this->drop('sys_workflow_approvals');
    }
};
