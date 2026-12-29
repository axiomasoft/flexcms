<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS pub_redirects (
    installation_id uuid NOT NULL,
    site_id text NOT NULL,
    source_path text NOT NULL,
    target_url text,
    status_code integer NOT NULL DEFAULT 301,
    active boolean NOT NULL DEFAULT true,
    note text,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (installation_id, site_id, source_path),
    CHECK (source_path LIKE '/%' AND length(source_path) <= 1536),
    CHECK (status_code IN (301, 302, 410)),
    CHECK (status_code = 410 OR (target_url IS NOT NULL AND length(target_url) > 0 AND length(target_url) <= 2048))
);

CREATE INDEX IF NOT EXISTS pub_redirects_active_idx
    ON pub_redirects (installation_id, site_id, active);
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS pub_redirects;');
    }
};
