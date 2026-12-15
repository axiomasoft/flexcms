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
        $this->db()->statement('CREATE INDEX CONCURRENTLY cst_pickup_points_title_ix ON cst_pickup_points (title)');
    }
};
