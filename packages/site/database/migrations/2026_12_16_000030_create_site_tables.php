<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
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
            throw new LogicException('site_requires_pgsql');
        }

        $this->create('site_groups', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('group_id');
            $table->string('handle', 64)->collation('C');
            $table->string('title', 160);
            $table->timestampTz('created_at', 6);
            $table->primary(['installation_id', 'group_id'], 'site_groups_pk');
            $table->unique(['installation_id', 'handle'], 'site_groups_handle_uq');
        });
        $this->check('site_groups', 'ck', "handle ~ '^[a-z0-9][a-z0-9-]{0,63}$'");

        $this->create('site_sites', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->uuid('group_id')->nullable();
            $table->string('account_id', 128)->collation('C');
            $table->string('handle', 64)->collation('C');
            $table->string('title', 160);
            $table->string('default_locale', 16)->collation('C');
            $table->jsonb('enabled_locales');
            $table->uuid('canonical_binding')->nullable();
            $table->boolean('is_active')->default(false);
            $table->bigInteger('version')->default(1);
            $table->timestampTz('created_at', 6);
            $table->timestampTz('updated_at', 6);
            $table->primary(['installation_id', 'site_id'], 'site_sites_pk');
            $table->unique(['installation_id', 'handle'], 'site_sites_handle_uq');
            $table->foreign(['installation_id', 'group_id'], 'site_sites_group_fk')
                ->references(['installation_id', 'group_id'])
                ->on('site_groups')
                ->restrictOnDelete();
        });
        $this->check(
            'site_sites',
            'ck',
            "account_id <> '' AND handle ~ '^[a-z0-9][a-z0-9-]{0,63}$' "
            .'AND version > 0 '
            ."AND (jsonb_typeof(enabled_locales) = 'array' AND jsonb_array_length(enabled_locales) >= 1) IS TRUE",
        );

        $this->create('site_bindings', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('binding_id');
            $table->uuid('site_id');
            $table->string('host', 253)->collation('C');
            $table->string('path_prefix', 256)->collation('C')->default('/');
            $table->string('locale', 16)->collation('C')->nullable();
            $table->boolean('is_canonical')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestampTz('created_at', 6);
            $table->primary(['installation_id', 'binding_id'], 'site_bindings_pk');
            $table->unique(['installation_id', 'site_id', 'binding_id'], 'site_bindings_site_binding_uq');
            $table->unique(['installation_id', 'host', 'path_prefix'], 'site_bindings_host_prefix_uq');
            $table->foreign(['installation_id', 'site_id'], 'site_bindings_site_fk')
                ->references(['installation_id', 'site_id'])
                ->on('site_sites')
                ->restrictOnDelete();
        });
        $this->check(
            'site_bindings',
            'ck',
            "host = lower(host) AND host <> '' AND position('..' IN host) = 0 "
            ."AND left(path_prefix, 1) = '/' "
            ."AND position('//' IN path_prefix) = 0 "
            ."AND (path_prefix = '/' OR right(path_prefix, 1) <> '/')",
        );
        $db->statement('CREATE UNIQUE INDEX site_bindings_canonical_uq ON site_bindings (installation_id, site_id) WHERE is_canonical IS TRUE');
        $db->statement('CREATE INDEX site_bindings_lookup_ix ON site_bindings (installation_id, host, char_length(path_prefix) DESC) WHERE is_active IS TRUE');
        $db->statement(
            'ALTER TABLE site_sites ADD CONSTRAINT site_sites_canonical_binding_fk '
            .'FOREIGN KEY (installation_id, site_id, canonical_binding) '
            .'REFERENCES site_bindings (installation_id, site_id, binding_id) '
            .'DEFERRABLE INITIALLY DEFERRED',
        );

        $this->create('users', function (Blueprint $table): void {
            $table->uuid('id');
            $table->uuid('installation_id');
            $table->string('email', 191)->collation('C');
            $table->string('name', 160);
            $table->string('password', 255);
            $table->text('mfa_secret')->nullable();
            $table->timestampTz('mfa_confirmed_at', 6)->nullable();
            $table->boolean('is_active')->default(true);
            $table->bigInteger('version')->default(1);
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->timestampTz('created_at', 6);
            $table->timestampTz('updated_at', 6);
            $table->primary(['id'], 'users_pk');
            $table->unique(['installation_id', 'email'], 'users_email_uq');
        });
        $this->check('users', 'ck', "email = lower(email) AND btrim(email) <> '' AND version > 0");

        $this->create('customers', function (Blueprint $table): void {
            $table->uuid('id');
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->string('email', 191)->collation('C');
            $table->string('name', 160);
            $table->string('password', 255);
            $table->timestampTz('email_verified_at', 6)->nullable();
            $table->boolean('is_active')->default(true);
            $table->bigInteger('version')->default(1);
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->timestampTz('created_at', 6);
            $table->timestampTz('updated_at', 6);
            $table->primary(['id'], 'customers_pk');
            $table->unique(['installation_id', 'site_id', 'email'], 'customers_email_uq');
            $table->foreign(['installation_id', 'site_id'], 'customers_site_fk')
                ->references(['installation_id', 'site_id'])
                ->on('site_sites')
                ->restrictOnDelete();
        });
        $this->check('customers', 'ck', "email = lower(email) AND btrim(email) <> '' AND version > 0");
    }
};
