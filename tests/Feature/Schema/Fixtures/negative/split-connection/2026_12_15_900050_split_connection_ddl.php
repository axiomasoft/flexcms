<?php

declare(strict_types=1);

use Illuminate\Database\DatabaseManager;
use Packman\Schema\Laravel\PackmanMigration;

return new class extends PackmanMigration
{
    protected function hasTables(): bool
    {
        return false;
    }

    public function up(): void
    {
        // Deliberately executes DDL on a different PostgreSQL connection to test N02 split_connection detection.
        $foreign = app(DatabaseManager::class)->connection('app_b');
        $foreign->statement('CREATE TABLE IF NOT EXISTS cst_split_leak (id uuid PRIMARY KEY)');
    }
};
