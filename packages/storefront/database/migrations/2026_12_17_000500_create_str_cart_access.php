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
        $this->create('str_cart_access', function (Blueprint $t): void {
            $t->uuid('installation_id');
            $t->uuid('site_id');
            $t->uuid('cart_id');
            $t->string('subject_hash', 64);
            $t->string('restore_epoch', 64);
            $t->integer('generation')->default(1);
            $t->timestampTz('revoked_at')->nullable();
            $t->primary(['installation_id', 'cart_id'], 'str_cart_access_pk');
        });
    }
};
