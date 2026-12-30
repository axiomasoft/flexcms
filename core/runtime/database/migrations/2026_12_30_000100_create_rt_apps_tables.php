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
        $db = $this->db();
        if ($db->getDriverName() !== 'pgsql') {
            throw new LogicException('runtime_requires_pgsql');
        }

        $db->statement(<<<'SQL'
            CREATE TABLE rt_apps (
                installation_id uuid NOT NULL,
                app_id          uuid PRIMARY KEY,
                slug            varchar(48) COLLATE "C" NOT NULL,
                wire_prefix     text COLLATE "C" GENERATED ALWAYS AS (replace(slug, '-', '_')) STORED,
                title           varchar(200) NOT NULL,
                isolation_mode  varchar(16) COLLATE "C" NOT NULL,
                schema_version  integer NOT NULL DEFAULT 1,
                is_active       boolean NOT NULL DEFAULT true,
                version         bigint NOT NULL DEFAULT 1,
                created_at      timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                updated_at      timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT rt_apps_inst_app_uq UNIQUE (installation_id, app_id),
                CONSTRAINT rt_apps_slug_uq UNIQUE (installation_id, slug),
                CONSTRAINT rt_apps_wire_prefix_uq UNIQUE (installation_id, wire_prefix),
                CONSTRAINT rt_apps_slug_ck CHECK ((slug ~ '^[a-z](?:[a-z0-9]|-(?=[a-z0-9])){1,47}$') IS TRUE),
                CONSTRAINT rt_apps_isolation_ck CHECK ((isolation_mode IN ('single', 'tenant')) IS TRUE),
                CONSTRAINT rt_apps_version_ck CHECK ((version >= 1) IS TRUE)
            )
            SQL);

        $db->statement(<<<'SQL'
            CREATE TABLE rt_app_module_bindings (
                installation_id uuid NOT NULL,
                app_id          uuid NOT NULL,
                module_id       varchar(128) COLLATE "C" NOT NULL,
                state           varchar(24) COLLATE "C" NOT NULL,
                config_revision bigint NOT NULL DEFAULT 1,
                updated_at      timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                PRIMARY KEY (app_id, module_id),
                CONSTRAINT rt_amb_parent_fk FOREIGN KEY (installation_id, app_id)
                    REFERENCES rt_apps (installation_id, app_id) ON DELETE CASCADE,
                CONSTRAINT rt_amb_state_ck CHECK ((state IN ('enabled', 'disabled', 'degraded')) IS TRUE)
            )
            SQL);
    }

    public function down(): void
    {
        $this->drop('rt_app_module_bindings');
        $this->drop('rt_apps');
    }
};
