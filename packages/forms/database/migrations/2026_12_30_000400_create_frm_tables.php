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
        $this->db()->unprepared(<<<'SQL'
CREATE TABLE frm_forms (
    id              uuid PRIMARY KEY,
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    handle          varchar(96) COLLATE "C" NOT NULL,
    title           varchar(160) NOT NULL,
    schema_json     jsonb NOT NULL,
    retention_days  integer NOT NULL DEFAULT 90,
    notify_config   jsonb NOT NULL DEFAULT '{}'::jsonb,
    webhook_event   varchar(96) NULL,
    is_active       boolean NOT NULL DEFAULT true,
    version         bigint NOT NULL DEFAULT 1,
    CONSTRAINT frm_forms_uq UNIQUE (installation_id, site_id, handle),
    CONSTRAINT frm_forms_ck CHECK (retention_days BETWEEN 1 AND 3650)
);

CREATE TABLE frm_submissions (
    id              uuid PRIMARY KEY,
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    form_id         uuid NOT NULL REFERENCES frm_forms (id) ON DELETE RESTRICT,
    sender_hash     char(64) NOT NULL,
    operation_key   varchar(64) COLLATE "C" NOT NULL,
    input_hash      char(64) NOT NULL,
    payload_json    jsonb NOT NULL,
    status          varchar(16) NOT NULL DEFAULT 'new',
    created_at      timestamptz(6) NOT NULL,
    CONSTRAINT frm_submissions_idem_uq UNIQUE (installation_id, site_id, form_id, sender_hash, operation_key),
    CONSTRAINT frm_submissions_ck CHECK (status IN ('new', 'read', 'archived', 'spam'))
);
CREATE INDEX frm_submissions_retention_ix
    ON frm_submissions (installation_id, site_id, form_id, created_at);
SQL);
    }

    public function down(): void
    {
        $this->db()->unprepared(<<<'SQL'
DROP TABLE IF EXISTS frm_submissions;
DROP TABLE IF EXISTS frm_forms;
SQL);
    }
};
