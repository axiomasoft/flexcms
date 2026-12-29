<?php

declare(strict_types=1);

use Commerz\Schema\CommerzMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends CommerzMigration
{
    public function up(): void
    {
        $lines = $this->table('cart_lines');
        $this->schema()->table($lines, static function (Blueprint $table): void {
            $table->string('qty_unit', 32)->default('each');
            $table->smallInteger('qty_scale')->default(0);
        });

        // SQLite integers already hold the entire range of scaled quantities.
        if ($this->db()->getDriverName() === 'pgsql') {
            $this->schema()->table($lines, static function (Blueprint $table): void {
                $table->bigInteger('quantity')->change();
            });
            $this->check($lines, 'qty_scale_valid', 'qty_scale between 0 and 6');
            $this->check($lines, 'qty_unit_valid', "qty_unit ~ '^[A-Za-z][A-Za-z0-9._-]{0,31}$'");
        }
    }

    public function down(): void
    {
        $lines = $this->table('cart_lines');
        if ($this->db()->table($lines)->where('qty_unit', '<>', 'each')->orWhere('qty_scale', '<>', 0)->exists()) {
            throw new RuntimeException('Cannot discard units or scales of existing cart lines.');
        }

        $this->schema()->table($lines, static function (Blueprint $table): void {
            $table->dropColumn(['qty_unit', 'qty_scale']);
        });
        if ($this->db()->getDriverName() === 'pgsql') {
            $this->schema()->table($lines, static function (Blueprint $table): void {
                $table->integer('quantity')->change();
            });
        }
    }
};
