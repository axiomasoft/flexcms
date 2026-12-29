<?php

declare(strict_types=1);

use Commerz\Schema\CommerzMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends CommerzMigration
{
    public function up(): void
    {
        $levels = $this->table('stock_levels');
        $movements = $this->table('stock_movements');

        if ($this->db()->getDriverName() !== 'pgsql') {
            $this->schema()->table($levels, static function (Blueprint $table) use ($levels): void {
                $table->index(['location_id', 'id'], "{$levels}_loc_id_ix");
                $table->index(['stock_item_id', 'id'], "{$levels}_item_id_ix");
            });

            $this->schema()->table($movements, static function (Blueprint $table) use ($movements): void {
                $table->index(['location_id', 'id'], "{$movements}_loc_id_ix");
            });

            return;
        }

        // Matches LevelQueries::levels() and LevelQueries::movements() keyset pagination over 1M+ stock rows.
        $this->db()->statement("create index if not exists \"{$levels}_loc_id_ix\" on \"{$levels}\" (location_id, id)");
        $this->db()->statement("create index if not exists \"{$levels}_item_id_ix\" on \"{$levels}\" (stock_item_id, id)");
        $this->db()->statement("create index if not exists \"{$movements}_loc_id_ix\" on \"{$movements}\" (location_id, id)");
    }

    public function down(): void
    {
        $levels = $this->table('stock_levels');
        $movements = $this->table('stock_movements');

        if ($this->db()->getDriverName() !== 'pgsql') {
            $this->schema()->table($movements, static fn (Blueprint $t) => $t->dropIndex("{$movements}_loc_id_ix"));
            $this->schema()->table($levels, static function (Blueprint $t) use ($levels): void {
                $t->dropIndex("{$levels}_item_id_ix");
                $t->dropIndex("{$levels}_loc_id_ix");
            });

            return;
        }

        $this->db()->statement("drop index if exists \"{$movements}_loc_id_ix\"");
        $this->db()->statement("drop index if exists \"{$levels}_item_id_ix\"");
        $this->db()->statement("drop index if exists \"{$levels}_loc_id_ix\"");
    }
};
