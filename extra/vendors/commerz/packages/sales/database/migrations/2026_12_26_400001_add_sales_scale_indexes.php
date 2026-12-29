<?php

declare(strict_types=1);

use Commerz\Schema\CommerzMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends CommerzMigration
{
    public function up(): void
    {
        $orders = $this->table('orders');
        $carts = $this->table('carts');

        if ($this->db()->getDriverName() !== 'pgsql') {
            $this->schema()->table($orders, static function (Blueprint $table) use ($orders): void {
                $table->index(['placed_at', 'id'], "{$orders}_placed_id_ix");
                $table->index(['channel_id', 'placed_at', 'id'], "{$orders}_ch_placed_id_ix");
                $table->index(['customer_ref', 'placed_at', 'id'], "{$orders}_cust_placed_id_ix");
                $table->index(['state', 'placed_at', 'id'], "{$orders}_state_placed_id_ix");
            });

            $this->schema()->table($carts, static function (Blueprint $table) use ($carts): void {
                $table->index(['customer_ref', 'state', 'updated_at'], "{$carts}_cust_st_upd_ix");
                $table->index(['state', 'updated_at'], "{$carts}_st_upd_ix");
            });

            return;
        }

        // Exact DESC composite indexes matching DatabaseOrders::list() keyset pagination (placed_at desc, id desc).
        $this->db()->statement("create index if not exists \"{$orders}_placed_id_ix\" on \"{$orders}\" (placed_at desc, id desc)");
        $this->db()->statement("create index if not exists \"{$orders}_ch_placed_id_ix\" on \"{$orders}\" (channel_id, placed_at desc, id desc)");
        $this->db()->statement("create index if not exists \"{$orders}_cust_placed_id_ix\" on \"{$orders}\" (customer_ref, placed_at desc, id desc)");
        $this->db()->statement("create index if not exists \"{$orders}_state_placed_id_ix\" on \"{$orders}\" (state, placed_at desc, id desc)");

        // Fast customer cart lookup & open cart expiry/cleanup scans.
        $this->db()->statement("create index if not exists \"{$carts}_cust_st_upd_ix\" on \"{$carts}\" (customer_ref, state, updated_at)");
        $this->db()->statement("create index if not exists \"{$carts}_open_upd_ix\" on \"{$carts}\" (updated_at, id) where state = 'open'");
    }

    public function down(): void
    {
        $orders = $this->table('orders');
        $carts = $this->table('carts');

        if ($this->db()->getDriverName() !== 'pgsql') {
            $this->schema()->table($carts, static function (Blueprint $t) use ($carts): void {
                $t->dropIndex("{$carts}_st_upd_ix");
                $t->dropIndex("{$carts}_cust_st_upd_ix");
            });
            $this->schema()->table($orders, static function (Blueprint $t) use ($orders): void {
                $t->dropIndex("{$orders}_state_placed_id_ix");
                $t->dropIndex("{$orders}_cust_placed_id_ix");
                $t->dropIndex("{$orders}_ch_placed_id_ix");
                $t->dropIndex("{$orders}_placed_id_ix");
            });

            return;
        }

        $this->db()->statement("drop index if exists \"{$carts}_open_upd_ix\"");
        $this->db()->statement("drop index if exists \"{$carts}_cust_st_upd_ix\"");
        $this->db()->statement("drop index if exists \"{$orders}_state_placed_id_ix\"");
        $this->db()->statement("drop index if exists \"{$orders}_cust_placed_id_ix\"");
        $this->db()->statement("drop index if exists \"{$orders}_ch_placed_id_ix\"");
        $this->db()->statement("drop index if exists \"{$orders}_placed_id_ix\"");
    }
};
