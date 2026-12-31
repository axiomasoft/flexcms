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
            throw new LogicException('identity_requires_pgsql');
        }

        $this->create('users', function (Blueprint $table): void {
            $table->uuid('id');
            $table->uuid('installation_id');
            $table->string('email', 191)->collation('C');
            $table->string('name', 160);
            $table->string('password', 255)->nullable();
            $table->text('mfa_secret')->nullable();
            $table->timestampTz('mfa_confirmed_at', 6)->nullable();
            $table->boolean('is_active')->default(true);
            $table->bigInteger('version')->default(1);
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
            $table->primary(['id'], 'users_pk');
            $table->unique(['installation_id', 'email'], 'users_email_uq');
        });
        $this->check('users', 'ck', "email = lower(email) AND btrim(email) <> '' AND version > 0");

        $this->create('customers', function (Blueprint $table): void {
            $table->uuid('id');
            $table->uuid('installation_id');
            $table->string('scope_type', 32)->collation('C');
            $table->uuid('scope_id');
            $table->string('email', 191)->collation('C');
            $table->string('name', 160);
            $table->string('password', 255);
            $table->timestampTz('email_verified_at', 6)->nullable();
            $table->boolean('is_active')->default(true);
            $table->bigInteger('version')->default(1);
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
            $table->primary(['id'], 'customers_pk');
            $table->unique(['installation_id', 'scope_type', 'scope_id', 'email'], 'customers_email_uq');
        });
        $this->check(
            'customers',
            'ck',
            "scope_type ~ '^[a-z][a-z0-9_]{1,31}$' AND email = lower(email) AND btrim(email) <> '' AND version > 0",
        );
    }

    public function down(): void
    {
        $this->drop('customers');
        $this->drop('users');
    }
};
