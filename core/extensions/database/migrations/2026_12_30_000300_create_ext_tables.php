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
CREATE TABLE ext_packages (
    installation_id uuid NOT NULL,
    package_id      varchar(128) COLLATE "C" NOT NULL,
    version         varchar(64) COLLATE "C" NOT NULL,
    digest          char(64) NOT NULL,
    kind            varchar(16) NOT NULL,
    status          varchar(16) NOT NULL DEFAULT 'prepared',
    publisher       varchar(128) NOT NULL DEFAULT '',
    renderer        varchar(96) NOT NULL DEFAULT 'notice.v1',
    manifest_json   jsonb NOT NULL DEFAULT '{}'::jsonb,
    installed_at    timestamptz(6) NOT NULL,
    CONSTRAINT ext_packages_pk PRIMARY KEY (installation_id, package_id, version),
    CONSTRAINT ext_packages_digest_uq UNIQUE (installation_id, package_id, digest),
    CONSTRAINT ext_packages_ck CHECK (
        kind IN ('data', 'block', 'theme')
        AND status IN ('prepared', 'active', 'disabled', 'revoked')
        AND digest ~ '^[0-9a-f]{64}$'
        AND package_id <> ''
        AND version <> ''
    )
);

CREATE TABLE ext_purchases (
    installation_id uuid NOT NULL,
    package_id      varchar(128) COLLATE "C" NOT NULL,
    entitlement_id  uuid NOT NULL,
    receipt_digest  char(64) NOT NULL,
    expires_at      timestamptz(6) NULL,
    status          varchar(16) NOT NULL DEFAULT 'active',
    site_id         uuid NULL,
    publisher       varchar(128) NOT NULL DEFAULT '',
    version         varchar(64) COLLATE "C" NOT NULL DEFAULT '',
    profile         varchar(16) NOT NULL DEFAULT 'cms',
    revoked_at      timestamptz(6) NULL,
    CONSTRAINT ext_purchases_pk PRIMARY KEY (installation_id, package_id),
    CONSTRAINT ext_purchases_ck CHECK (
        receipt_digest ~ '^[0-9a-f]{64}$'
        AND status IN ('active', 'expired', 'revoked')
    )
);

CREATE TABLE ext_scope_grants (
    installation_id uuid NOT NULL,
    scope_type      varchar(32) COLLATE "C" NOT NULL,
    scope_id        varchar(64) COLLATE "C" NOT NULL,
    package_id      varchar(128) COLLATE "C" NOT NULL,
    digest          char(64) NOT NULL,
    grant_version   bigint NOT NULL DEFAULT 1,
    enabled         boolean NOT NULL DEFAULT false,
    updated_at      timestamptz(6) NOT NULL,
    entitlement_id  uuid NULL,
    disabled_at     timestamptz(6) NULL,
    revoked_at      timestamptz(6) NULL,
    CONSTRAINT ext_scope_grants_pk PRIMARY KEY (installation_id, scope_type, scope_id, package_id),
    CONSTRAINT ext_scope_grants_package_fk FOREIGN KEY (installation_id, package_id, digest)
        REFERENCES ext_packages (installation_id, package_id, digest) ON DELETE RESTRICT,
    CONSTRAINT ext_scope_grants_ck CHECK (
        (scope_type ~ '^[a-z][a-z0-9_]{1,31}$') IS TRUE
        AND grant_version > 0
        AND digest ~ '^[0-9a-f]{64}$'
    )
);
CREATE INDEX ext_scope_grants_package_ix
    ON ext_scope_grants (installation_id, package_id, digest);

CREATE TABLE ext_requests (
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    action          varchar(16) NOT NULL,
    operation_key   varchar(128) COLLATE "C" NOT NULL,
    package_id      varchar(128) COLLATE "C" NOT NULL,
    desired_version varchar(64) COLLATE "C" NOT NULL,
    expected_ver    bigint NOT NULL,
    input_hash      char(64) NOT NULL,
    stage           varchar(16) NOT NULL DEFAULT 'requested',
    restore_epoch   char(64) NOT NULL,
    lease_no        bigint NOT NULL DEFAULT 0,
    lease_owner     uuid NULL,
    lease_until     timestamptz(6) NULL,
    available_at    timestamptz(6) NOT NULL,
    error_code      varchar(64) NULL,
    result_refs     jsonb NULL,
    subject_id      uuid NULL,
    entitlement_id  uuid NULL,
    digest          char(64) NULL,
    release_id      varchar(128) NULL,
    history         jsonb NOT NULL DEFAULT '["requested"]'::jsonb,
    CONSTRAINT ext_requests_pk PRIMARY KEY (installation_id, site_id, action, operation_key),
    CONSTRAINT ext_requests_ck CHECK (
        action IN ('install', 'enable', 'disable')
        AND operation_key <> ''
        AND package_id <> ''
        AND desired_version <> ''
        AND expected_ver >= 0
        AND input_hash ~ '^[0-9a-f]{64}$'
        AND stage IN ('requested', 'claimed', 'verified', 'prepared', 'enabled', 'disabled', 'rejected')
        AND (lease_owner IS NULL) = (lease_until IS NULL)
        AND (lease_owner IS NULL OR (stage IN ('claimed', 'verified', 'prepared') AND lease_no > 0))
        AND restore_epoch ~ '^[0-9a-f]{64}$'
        AND (stage = 'rejected') = (error_code IS NOT NULL)
        AND (result_refs IS NULL OR jsonb_typeof(result_refs) = 'object')
    )
);
CREATE UNIQUE INDEX ext_requests_pending_uq
    ON ext_requests (installation_id, package_id)
    WHERE stage IN ('requested', 'claimed', 'verified', 'prepared');
CREATE INDEX ext_requests_due_ix
    ON ext_requests (installation_id, restore_epoch, available_at, package_id)
    WHERE stage IN ('requested', 'claimed', 'verified', 'prepared');
SQL);
    }

    public function down(): void
    {
        $this->db()->unprepared(<<<'SQL'
DROP TABLE IF EXISTS ext_requests;
DROP TABLE IF EXISTS ext_scope_grants;
DROP TABLE IF EXISTS ext_purchases;
DROP TABLE IF EXISTS ext_packages;
SQL);
    }
};
