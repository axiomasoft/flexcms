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
-- Local catalogue populated only from confirmed purchases by the trusted test issuer.
CREATE TABLE ext_purchases (
    installation_id uuid NOT NULL,
    site_id uuid NOT NULL,
    grant_id varchar(128) NOT NULL,
    publisher varchar(128) NOT NULL,
    package_id varchar(128) NOT NULL,
    version varchar(64) NOT NULL,
    digest varchar(64) NOT NULL CHECK (digest ~ '^[0-9a-f]{64}$'),
    profile varchar(16) NOT NULL,
    expires_at timestamptz,
    revoked_at timestamptz,
    PRIMARY KEY (installation_id, site_id, grant_id),
    UNIQUE (installation_id, site_id, package_id)
);

-- Extensions. Версию одного издателя под тем же названием нельзя заменить.
CREATE TABLE ext_packages (
    installation_id uuid NOT NULL,
    package_id varchar(128) NOT NULL,
    version varchar(64) NOT NULL,
    publisher varchar(128) NOT NULL,
    digest varchar(64) NOT NULL,
    renderer varchar(96) NOT NULL,
    prepared_at timestamptz(6) NOT NULL,
    CONSTRAINT ext_packages_pk PRIMARY KEY (installation_id, package_id, version),
    CONSTRAINT ext_packages_digest_uq UNIQUE (installation_id, package_id, digest),
    CONSTRAINT ext_packages_valid_ck CHECK (publisher <> '' AND version <> ''
        AND package_id <> '' AND renderer <> '' AND digest ~ '^[0-9a-f]{64}$')
);

CREATE TABLE ext_site_grants (
    installation_id uuid NOT NULL,
    site_id uuid NOT NULL,
    package_id varchar(128) NOT NULL,
    digest varchar(64) NOT NULL,
    grant_id varchar(128) NOT NULL,
    version bigint NOT NULL,
    enabled_at timestamptz(6) NOT NULL,
    disabled_at timestamptz(6),
    revoked_at timestamptz(6),
    CONSTRAINT ext_site_grants_pk PRIMARY KEY (installation_id, site_id, package_id),
    CONSTRAINT ext_site_grants_package_fk FOREIGN KEY (installation_id, package_id, digest)
        REFERENCES ext_packages (installation_id, package_id, digest) ON DELETE RESTRICT,
    CONSTRAINT ext_site_grants_valid_ck CHECK (
        grant_id <> '' AND version > 0 AND (revoked_at IS NULL OR disabled_at IS NOT NULL))
);
CREATE INDEX ext_site_grants_package_ix ON ext_site_grants (installation_id, package_id, digest);

CREATE TABLE ext_requests (
    installation_id uuid NOT NULL,
    site_id uuid NOT NULL,
    action varchar(16) NOT NULL,
    operation_key varchar(128) NOT NULL,
    subject_id uuid NOT NULL,
    package_id varchar(128) NOT NULL,
    grant_id varchar(128) NOT NULL,
    digest varchar(64) NOT NULL,
    release_id varchar(128) NOT NULL,
    member_version bigint NOT NULL,
    history jsonb NOT NULL DEFAULT '["requested"]',
    desired_version varchar(64) NOT NULL,
    expected_version bigint NOT NULL,
    input_hash varchar(64) NOT NULL,
    stage varchar(16) NOT NULL DEFAULT 'requested',
    restore_epoch varchar(64) NOT NULL,
    lease_no bigint NOT NULL DEFAULT 0,
    lease_owner uuid,
    lease_until timestamptz(6),
    available_at timestamptz(6) NOT NULL,
    error_code varchar(64),
    result_refs jsonb,
    CONSTRAINT ext_requests_pk PRIMARY KEY (installation_id, site_id, action, operation_key),
    CONSTRAINT ext_requests_input_ck CHECK (action IN ('install','enable','disable')
        AND operation_key <> '' AND package_id <> '' AND desired_version <> ''
        AND expected_version >= 0 AND input_hash ~ '^[0-9a-f]{64}$'
        AND restore_epoch ~ '^[0-9a-f]{64}$'),
    CONSTRAINT ext_requests_stage_ck CHECK (
        stage IN ('requested','claimed','verified','prepared','enabled','disabled','rejected')
        AND (stage = 'rejected') = (error_code IS NOT NULL)
        AND (stage IN ('enabled','disabled')) = (result_refs IS NOT NULL)
        AND (result_refs IS NULL OR jsonb_typeof(result_refs) = 'object')
        AND (stage <> 'disabled' OR action = 'disable')
        AND (stage <> 'enabled' OR action <> 'disable')),
    CONSTRAINT ext_requests_lease_ck CHECK (
        lease_no >= 0 AND (lease_owner IS NULL) = (lease_until IS NULL)
        AND (lease_owner IS NULL OR (stage IN ('claimed','verified','prepared') AND lease_no > 0)))
);
CREATE UNIQUE INDEX ext_requests_pending_uq ON ext_requests (installation_id, package_id)
    WHERE stage IN ('requested','claimed','verified','prepared');
CREATE INDEX ext_requests_due_ix ON ext_requests
    (installation_id, restore_epoch, available_at, package_id)
    WHERE stage IN ('requested','claimed','verified','prepared');
SQL);
    }
};
