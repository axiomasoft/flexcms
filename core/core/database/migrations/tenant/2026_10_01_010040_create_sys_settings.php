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
            CREATE TABLE sys_settings (
                id             uuid PRIMARY KEY,
                tenant_id      uuid NULL,
                scope_type     varchar(32) COLLATE "C" NOT NULL DEFAULT 'global',
                scope_id       uuid NULL,
                namespace      varchar(64) COLLATE "C" NOT NULL,
                setting_key    varchar(128) COLLATE "C" NOT NULL,
                value_json     jsonb NOT NULL,
                is_secret      boolean NOT NULL DEFAULT false,
                public_safe    boolean NOT NULL DEFAULT false,
                autoload       boolean NOT NULL DEFAULT false,
                version        bigint NOT NULL DEFAULT 1,
                updated_at     timestamptz(6) NOT NULL,
                CONSTRAINT sys_settings_scope_ck CHECK (
                    scope_type IN ('global', 'tenant', 'site')
                    AND (
                        (scope_type = 'global' AND tenant_id IS NULL AND scope_id IS NULL)
                        OR (scope_type = 'tenant' AND tenant_id IS NOT NULL AND scope_id IS NULL)
                        OR (scope_type = 'site' AND tenant_id IS NOT NULL AND scope_id IS NOT NULL)
                    )
                ),
                CONSTRAINT sys_settings_secret_ck CHECK (NOT (is_secret AND public_safe))
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX sys_settings_key_uq
                ON sys_settings (
                    COALESCE(tenant_id, '00000000-0000-0000-0000-000000000000'::uuid),
                    scope_type,
                    COALESCE(scope_id, '00000000-0000-0000-0000-000000000000'::uuid),
                    namespace,
                    setting_key
                )
            SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX sys_settings_autoload_ix
                ON sys_settings (tenant_id, scope_type, scope_id)
                WHERE autoload IS TRUE
            SQL);
    }

    public function down(): void
    {
        $this->drop('sys_settings');
    }
};
