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
            ALTER TABLE sys_workflow_approvals
                DROP CONSTRAINT sys_workflow_approvals_ck,
                ADD CONSTRAINT sys_workflow_approvals_ck CHECK (
                    status IN ('pending', 'approved', 'rejected', 'expired', 'executed')
                    AND payload_hash ~ '^[0-9a-f]{64}$'
                    AND (jsonb_typeof(items) = 'array') IS TRUE
                    AND (status = 'pending' OR decided_at IS NOT NULL)
                )
            SQL);

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX sys_workflow_approvals_token_uq
                ON sys_workflow_approvals (elicitation_token)
                WHERE elicitation_token IS NOT NULL
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS sys_workflow_approvals_token_uq');

        DB::statement(<<<'SQL'
            ALTER TABLE sys_workflow_approvals
                DROP CONSTRAINT sys_workflow_approvals_ck,
                ADD CONSTRAINT sys_workflow_approvals_ck CHECK (
                    status IN ('pending', 'approved', 'rejected', 'expired')
                    AND payload_hash ~ '^[0-9a-f]{64}$'
                    AND (jsonb_typeof(items) = 'array') IS TRUE
                    AND (status = 'pending' OR decided_at IS NOT NULL)
                )
            SQL);
    }
};
