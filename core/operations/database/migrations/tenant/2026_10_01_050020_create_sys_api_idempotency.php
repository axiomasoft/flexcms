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
            CREATE TABLE sys_api_idempotency (
                id               uuid PRIMARY KEY,
                tenant_id        uuid NOT NULL,
                scope_id         uuid NOT NULL,
                principal_key    varchar(191) COLLATE "C" NOT NULL,
                operation_id     varchar(255) COLLATE "C" NOT NULL,
                idempotency_key  varchar(255) COLLATE "C" NOT NULL,
                request_hash     char(64) NOT NULL,
                state            varchar(16) NOT NULL,
                http_status      smallint NULL,
                response_headers jsonb NOT NULL DEFAULT '{}'::jsonb,
                response_body    jsonb NULL,
                locked_until     timestamptz(6) NULL,
                expires_at       timestamptz(6) NULL,
                created_at       timestamptz(6) NOT NULL,
                updated_at       timestamptz(6) NOT NULL,
                CONSTRAINT sys_api_idempotency_state_ck CHECK (state IN ('in_progress', 'completed')),
                CONSTRAINT sys_api_idempotency_hash_ck CHECK (request_hash ~ '^[0-9a-f]{64}$')
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX sys_api_idempotency_uq
                ON sys_api_idempotency (tenant_id, scope_id, principal_key, operation_id, idempotency_key)
            SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX sys_api_idempotency_retention_ix
                ON sys_api_idempotency (state, expires_at)
            SQL);
    }

    public function down(): void
    {
        $this->drop('sys_api_idempotency');
    }
};
