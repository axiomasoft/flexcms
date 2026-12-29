<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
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
        $table = 'sys_lifecycle_locks';

        $this->create($table, function (Blueprint $table): void {
            $table->string('lock_key', 191)->collation('C');
            $table->primary(['lock_key'], 'sys_lifecycle_locks_pk');
            $table->uuid('owner_token');
            $table->string('operation', 64);
            $table->timestampTz('acquired_at', precision: 6);
            $table->timestampTz('lease_until', precision: 6);
            $table->timestampTz('heartbeat_at', precision: 6);
            $table->jsonb('meta')->default('{}');
        });

        DB::statement(
            "ALTER TABLE {$table} ADD CONSTRAINT sys_lifecycle_locks_ck CHECK (".
            "lock_key <> '' AND operation <> '' AND lease_until > acquired_at AND (jsonb_typeof(meta) = 'object') IS TRUE".
            ')',
        );
        DB::statement("CREATE INDEX sys_lifecycle_locks_lease_ix ON {$table} (lease_until)");
    }

    public function down(): void
    {
        $this->drop('sys_lifecycle_locks');
    }
};
