<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Vaulter\Idempotency\IdempotencyStore;
use Vaulter\Schema\VaulterMigration;

return new class extends VaulterMigration
{
    public function up(): void
    {
        $schema = $this->schema();
        $table = $this->table(IdempotencyStore::ENTITY);
        if (!$schema->hasColumn($table, 'request_hash_v2')) {
            $schema->table($table, static fn (Blueprint $blueprint) => $blueprint->char('request_hash_v2', 64)->nullable());
        }
    }

    public function down(): void
    {
        $this->schema()->table($this->table(IdempotencyStore::ENTITY), static fn (Blueprint $blueprint) => $blueprint->dropColumn('request_hash_v2'));
    }
};
