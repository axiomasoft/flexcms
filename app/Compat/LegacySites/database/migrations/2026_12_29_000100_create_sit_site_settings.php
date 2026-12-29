<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS sit_site_settings (
    installation_id uuid NOT NULL,
    site_id text NOT NULL,
    setting_key text NOT NULL,
    setting_value jsonb NOT NULL DEFAULT 'null'::jsonb,
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (installation_id, site_id, setting_key),
    CHECK (length(setting_key) BETWEEN 1 AND 128)
);
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS sit_site_settings;');
    }
};
