<?php

declare(strict_types=1);

use FlexCMS\Outbox\Classic\ClassicOutboxSchema;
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
        (new ClassicOutboxSchema)->install(DB::connection());
    }

    public function down(): void
    {
        $this->dropIfExists(ClassicOutboxSchema::RECEIPTS_TABLE);
        $this->dropIfExists(ClassicOutboxSchema::EVENTS_TABLE);
    }
};
