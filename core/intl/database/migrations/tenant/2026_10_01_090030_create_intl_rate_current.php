<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Packman\Schema\Laravel\PackmanMigration;

return new class extends PackmanMigration
{
    protected function hasTables(): bool
    {
        return false;
    }

    public function up(): void
    {
        $this->create('intl_rate_current', function (Blueprint $table): void {
            $table->string('base', 3);
            $table->string('quote', 3);
            $table->string('source', 128);
            $table->char('snapshot_id', 26);
            $table->decimal('generation', total: 20, places: 0)->default(0);
            $table->primary(['base', 'quote', 'source'], 'intl_rate_current_pk');
        });

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE intl_rate_current ADD CONSTRAINT intl_rate_current_snapshot_fk FOREIGN KEY (snapshot_id) REFERENCES intl_rate_snapshots (id) ON DELETE RESTRICT');
            DB::statement('ALTER TABLE intl_rate_current ADD CONSTRAINT intl_rate_current_generation_ck CHECK (generation BETWEEN 0 AND 18446744073709551615)');
        }

        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            DB::statement("CREATE TRIGGER intl_rate_current_snapshot_fk BEFORE INSERT ON intl_rate_current BEGIN SELECT CASE WHEN EXISTS (SELECT 1 FROM intl_rate_snapshots WHERE id = NEW.snapshot_id) THEN 0 ELSE RAISE(ABORT, 'invalid snapshot_id') END; END");
        }
    }

    public function down(): void
    {
        foreach (['intl_rate_current', 'intl_rate_batches', 'intl_rate_snapshots'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new LogicException('Rate snapshot tables require an approved retention receipt before removal.');
            }
        }

        $this->drop('intl_rate_current');
    }
};
