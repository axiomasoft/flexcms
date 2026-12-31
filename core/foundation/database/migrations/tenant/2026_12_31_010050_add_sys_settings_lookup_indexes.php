<?php

declare(strict_types=1);

use Packman\Schema\Laravel\PackmanMigration;

return new class extends PackmanMigration
{
    protected function hasTables(): bool
    {
        return false;
    }

    public function up(): void
    {
        $this->db()->statement(<<<'SQL'
            CREATE INDEX IF NOT EXISTS sys_settings_scope_ix
                ON sys_settings (tenant_id, scope_type, scope_id, scope_key)
                INCLUDE (namespace, setting_key, autoload)
            SQL);

        $this->db()->statement(<<<'SQL'
            CREATE INDEX IF NOT EXISTS sys_settings_key_lookup_ix
                ON sys_settings (namespace, setting_key, tenant_id, scope_type)
            SQL);
    }

    public function down(): void
    {
        $this->db()->statement('DROP INDEX IF EXISTS sys_settings_key_lookup_ix');
        $this->db()->statement('DROP INDEX IF EXISTS sys_settings_scope_ix');
    }
};
