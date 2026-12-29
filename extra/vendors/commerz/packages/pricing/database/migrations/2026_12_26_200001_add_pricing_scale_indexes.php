<?php

declare(strict_types=1);

use Commerz\Schema\CommerzMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends CommerzMigration
{
    public function up(): void
    {
        $prices = $this->table('prices');

        if ($this->db()->getDriverName() !== 'pgsql') {
            $this->schema()->table($prices, static function (Blueprint $table) use ($prices): void {
                $table->index(['price_list_id', 'sellable_ref', 'id'], "{$prices}_list_sellable_id_ix");
                $table->index(['price_list_id', 'sellable_ref', 'min_quantity'], "{$prices}_list_sellable_qty_ix");
            });

            return;
        }

        // Matches DatabasePrices::list() keyset order and accelerates PriceCandidates lookups across 1M+ prices.
        $this->db()->statement("create index if not exists \"{$prices}_list_sellable_id_ix\" on \"{$prices}\" (price_list_id, sellable_ref, id)");
        $this->db()->statement("create index if not exists \"{$prices}_list_sellable_qty_ix\" on \"{$prices}\" (price_list_id, sellable_ref, min_quantity, valid_from, valid_until)");
    }

    public function down(): void
    {
        $prices = $this->table('prices');

        if ($this->db()->getDriverName() !== 'pgsql') {
            $this->schema()->table($prices, static function (Blueprint $table) use ($prices): void {
                $table->dropIndex("{$prices}_list_sellable_qty_ix");
                $table->dropIndex("{$prices}_list_sellable_id_ix");
            });

            return;
        }

        $this->db()->statement("drop index if exists \"{$prices}_list_sellable_qty_ix\"");
        $this->db()->statement("drop index if exists \"{$prices}_list_sellable_id_ix\"");
    }
};
