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
        $this->create('str_cart_access', function (Blueprint $t): void {
            $t->uuid('installation_id');
            $t->uuid('site_id');
            $t->uuid('cart_id');
            $t->char('subject_hash', 64);
            $t->char('restore_epoch', 64);
            $t->integer('generation')->default(1);
            $t->timestampTz('revoked_at', 6)->nullable();
            $t->primary(['installation_id', 'cart_id'], 'str_cart_access_pk');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE str_cart_access
            ADD CONSTRAINT str_cart_access_ck CHECK (
                subject_hash ~ '^[0-9a-f]{64}$'
                AND restore_epoch ~ '^[0-9a-f]{64}$'
                AND generation > 0
            )
            SQL);
    }

    public function down(): void
    {
        $this->dropIfExists('str_cart_access');
    }
};
