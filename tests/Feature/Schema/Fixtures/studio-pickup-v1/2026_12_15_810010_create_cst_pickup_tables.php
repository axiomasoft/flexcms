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
        $this->create('cst_cities', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->string('id', 96)->collation('C');
            $table->string('locale', 16);
            $table->string('title', 120);
            $table->bigInteger('version')->default(1);
            $table->primary(['installation_id', 'site_id', 'id', 'locale'], 'cst_cities_pk');
        });
        $this->check('cst_cities', 'valid', "id <> '' AND locale <> '' AND btrim(title) <> '' AND version > 0");

        $this->create('cst_pickup_points', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->string('id', 96)->collation('C');
            $table->string('locale', 16);
            $table->bigInteger('version')->default(1);
            $table->string('title', 120);
            $table->string('address', 512)->nullable();
            $table->string('city_id', 96)->collation('C');
            $table->string('hours_text', 512)->nullable();
            $table->string('provider', 64)->nullable();
            $table->string('point_code', 191)->nullable();
            $table->primary(['installation_id', 'site_id', 'id', 'locale'], 'cst_pickup_points_pk');
            $table->foreign(['installation_id', 'site_id', 'city_id', 'locale'], 'cst_pickup_points_city_fk')
                ->references(['installation_id', 'site_id', 'id', 'locale'])
                ->on('cst_cities')
                ->restrictOnDelete();
            $table->index(
                ['installation_id', 'site_id', 'locale', 'city_id', 'id'],
                'cst_pickup_points_installation_id_site_id_locale_city_id_id_ix',
            );
        });
        $this->check(
            'cst_pickup_points',
            'valid',
            "id <> '' AND version > 0 AND btrim(title) <> '' AND (hours_text IS NULL OR btrim(hours_text) <> '')",
        );
        $this->check(
            'cst_pickup_points',
            'destination',
            "(provider IS NULL AND point_code IS NULL AND address IS NOT NULL AND btrim(address) <> '') "
            ."OR (provider IS NOT NULL AND point_code IS NOT NULL AND address IS NULL "
            ."AND provider COLLATE \"C\" ~ '^[a-z0-9][a-z0-9_.-]{0,63}$' "
            ."AND point_code COLLATE \"C\" ~ '^[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,190}$')",
        );

        $this->create('cst_pickup_photos', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->string('point_id', 96)->collation('C');
            $table->string('locale', 16);
            $table->smallInteger('position');
            $table->uuid('file_ref');
            $table->string('alt', 512);
            $table->boolean('decorative');
            $table->primary(['installation_id', 'site_id', 'point_id', 'locale', 'position'], 'cst_pickup_photos_pk');
            $table->foreign(['installation_id', 'site_id', 'point_id', 'locale'], 'cst_pickup_photos_point_fk')
                ->references(['installation_id', 'site_id', 'id', 'locale'])
                ->on('cst_pickup_points')
                ->restrictOnDelete();
            $table->index(
                ['installation_id', 'site_id', 'file_ref'],
                'cst_pickup_photos_installation_id_site_id_file_ref_ix',
            );
        });
        $this->check(
            'cst_pickup_photos',
            'presentation',
            "position > 0 AND ((decorative AND alt = '') OR (NOT decorative AND btrim(alt) <> ''))",
        );
    }
};
