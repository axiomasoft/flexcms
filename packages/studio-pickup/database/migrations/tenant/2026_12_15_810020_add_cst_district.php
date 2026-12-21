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

        $this->create('cst_pickup_district_state', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->string('point_id', 96)->collation('C');
            $table->string('locale', 16);
            $table->string('origin', 16);
            $table->string('source_digest', 64);
            $table->bigInteger('recorded_version');
            $table->primary(['installation_id', 'site_id', 'point_id', 'locale'], 'cst_pickup_district_state_pk');
            $table->foreign(['installation_id', 'site_id', 'point_id', 'locale'], 'cst_pickup_district_state_point_fk')
                ->references(['installation_id', 'site_id', 'id', 'locale'])
                ->on('cst_pickup_points')
                ->restrictOnDelete();
        });
        $this->check(
            'cst_pickup_district_state',
            'valid',
            "origin IN ('backfill', 'manual') AND length(source_digest) = 64 AND recorded_version > 0",
        );
    }
};
