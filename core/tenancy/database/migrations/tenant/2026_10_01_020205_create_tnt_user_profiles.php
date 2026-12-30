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
        $this->create('tnt_user_profiles', function (Blueprint $table): void {
            $table->uuid('user_id');
            $table->primary(['user_id'], 'tnt_user_profiles_pk');
            $table->string('phone', 32)->collation('C')->nullable();
            $table->string('locale', 16)->collation('C')->default('ru');
            $table->uuid('department_id')->nullable();
            $table->jsonb('settings')->default('{}');
            $table->timestampTz('last_login_at', precision: 6)->nullable();
            $table->timestampTz('identity_source_updated_at', precision: 6)->nullable();
            $table->timestampTz('synced_at', precision: 6)->nullable();
            $table->timestampTz('deleted_at', precision: 6)->nullable();
        });
    }

    public function down(): void
    {
        $this->drop('tnt_user_profiles');
    }
};
