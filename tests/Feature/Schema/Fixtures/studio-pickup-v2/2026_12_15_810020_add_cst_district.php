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
        $this->schema()->table('cst_pickup_points', function (Blueprint $table): void {
            $table->string('district', 120)->nullable();
        });
        $this->check('cst_pickup_points', 'district', "district IS NULL OR btrim(district) <> ''");
    }
};
