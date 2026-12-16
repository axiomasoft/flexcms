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
        $this->create('sit_sites', function (Blueprint $t): void {
            $t->uuid('installation_id');
            $t->uuid('site_id');
            $t->string('account_id', 128);
            $t->string('workspace_id', 128)->nullable();
            $t->string('locale', 16);
            $t->string('canonical_domain', 253)->collation('C');
            $t->bigInteger('version')->default(1);
            $t->boolean('active')->default(false);
            $t->primary(['installation_id', 'site_id'], 'sit_sites_pk');
        });
        $this->check('sit_sites', 'scope', "account_id <> '' AND workspace_id IS NULL AND locale <> '' AND version > 0");

        $this->create('sit_domains', function (Blueprint $t): void {
            $t->uuid('installation_id');
            $t->uuid('site_id');
            $t->string('host', 253)->collation('C');
            $t->primary(['installation_id', 'site_id', 'host'], 'sit_domains_pk');
            $t->unique(['installation_id', 'host'], 'sit_domains_host_uq');
            $t->foreign(['installation_id', 'site_id'], 'sit_domains_site_fk')->references(['installation_id', 'site_id'])->on('sit_sites')->restrictOnDelete();
        });
        $this->check('sit_domains', 'host', "host = lower(host) AND host <> '' AND position('..' IN host) = 0");
        $this->db()->statement('ALTER TABLE sit_sites ADD CONSTRAINT sit_sites_canonical_domain_fk
            FOREIGN KEY (installation_id, site_id, canonical_domain)
            REFERENCES sit_domains (installation_id, site_id, host) DEFERRABLE INITIALLY DEFERRED');

        $this->create('sit_users', function (Blueprint $t): void {
            $t->uuid('installation_id');
            $t->uuid('site_id');
            $t->uuid('subject_id');
            $t->string('login_key', 191)->collation('C');
            $t->string('password_hash');
            $t->bigInteger('version')->default(1);
            $t->timestampTz('revoked_at', 6)->nullable();
            $t->primary(['installation_id', 'site_id', 'subject_id'], 'sit_users_pk');
            $t->unique(['installation_id', 'subject_id'], 'sit_users_subject_uq');
            $t->unique(['installation_id', 'site_id', 'login_key'], 'sit_users_login_uq');
            $t->foreign(['installation_id', 'site_id'], 'sit_users_site_fk')->references(['installation_id', 'site_id'])->on('sit_sites')->restrictOnDelete();
        });
        $this->check('sit_users', 'valid', "version > 0 AND btrim(login_key) <> '' AND password_hash <> ''");

        $this->create('sit_nodes', function (Blueprint $t): void {
            $t->uuid('id')->primary('sit_nodes_pk');
            $t->uuid('installation_id');
            $t->uuid('site_id');
            $t->string('slug');
            $t->string('title');
            $t->string('published_title')->nullable();
            $t->bigInteger('version')->default(1);
            $t->unique(['installation_id', 'site_id', 'slug'], 'sit_nodes_slug_uq');
            $t->foreign(['installation_id', 'site_id'], 'sit_nodes_site_fk')->references(['installation_id', 'site_id'])->on('sit_sites')->restrictOnDelete();
        });

        $this->create('sit_work', function (Blueprint $t): void {
            $t->uuid('id')->primary('sit_work_pk');
            $t->uuid('installation_id');
            $t->uuid('site_id');
            $t->uuid('subject_id');
            $t->bigInteger('subject_version');
            $t->bigInteger('site_version');
            $t->string('action');
            $t->uuid('node_id');
            $t->bigInteger('expected_version');
            $t->string('title');
            $t->foreign(['installation_id', 'site_id', 'subject_id'], 'sit_work_subject_fk')
                ->references(['installation_id', 'site_id', 'subject_id'])->on('sit_users')->restrictOnDelete();
        });
    }
};
