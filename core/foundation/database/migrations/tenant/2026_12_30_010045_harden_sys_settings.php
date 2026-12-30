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
            ALTER TABLE sys_settings
                ADD COLUMN IF NOT EXISTS schema_version integer NOT NULL DEFAULT 1,
                ADD COLUMN IF NOT EXISTS scope_key varchar(128) COLLATE "C"
            SQL);

        DB::statement('UPDATE sys_settings SET autoload = false WHERE is_secret AND autoload');

        DB::statement('ALTER TABLE sys_settings DROP CONSTRAINT sys_settings_scope_ck');

        DB::statement(<<<'SQL'
            ALTER TABLE sys_settings
                ADD CONSTRAINT sys_settings_scope_ck CHECK (
                    (
                        (scope_type = 'global' AND tenant_id IS NULL AND scope_id IS NULL AND scope_key IS NULL)
                        OR (scope_type = 'tenant' AND tenant_id IS NOT NULL AND scope_id IS NULL AND scope_key IS NULL)
                        OR (scope_type NOT IN ('global', 'tenant')
                            AND scope_type ~ '^[a-z][a-z0-9_]{1,31}$'
                            AND tenant_id IS NOT NULL
                            AND num_nonnulls(scope_id, scope_key) = 1)
                    ) IS TRUE
                ),
                ADD CONSTRAINT sys_settings_no_secret_autoload_ck CHECK ((NOT (is_secret AND autoload)) IS TRUE)
            SQL);

        DB::statement('DROP INDEX IF EXISTS sys_settings_key_uq');

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX sys_settings_key_uq
                ON sys_settings (
                    COALESCE(tenant_id, '00000000-0000-0000-0000-000000000000'::uuid),
                    scope_type,
                    COALESCE(scope_id::text, ''),
                    COALESCE(scope_key, ''),
                    namespace,
                    setting_key
                )
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS sys_settings_key_uq');
        DB::statement('ALTER TABLE sys_settings DROP CONSTRAINT IF EXISTS sys_settings_no_secret_autoload_ck');
        DB::statement('ALTER TABLE sys_settings DROP CONSTRAINT IF EXISTS sys_settings_scope_ck');
        DB::statement(<<<'SQL'
            ALTER TABLE sys_settings
                ADD CONSTRAINT sys_settings_scope_ck CHECK (
                    scope_type IN ('global', 'tenant', 'site')
                    AND (
                        (scope_type = 'global' AND tenant_id IS NULL AND scope_id IS NULL)
                        OR (scope_type = 'tenant' AND tenant_id IS NOT NULL AND scope_id IS NULL)
                        OR (scope_type = 'site' AND tenant_id IS NOT NULL AND scope_id IS NOT NULL)
                    )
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
        DB::statement('ALTER TABLE sys_settings DROP COLUMN IF EXISTS scope_key, DROP COLUMN IF EXISTS schema_version');
    }
};
