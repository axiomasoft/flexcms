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
        $this->create('srch_dirty', function (Blueprint $table): void {
            $table->char('lane_key', 64);
            $table->bigInteger('seq');
            $table->uuid('scope_id');
            $table->string('locale', 16)->default('en');
            $table->string('visibility', 16)->default('internal');
            $table->string('source', 128);
            $table->string('event_id', 128);
            $table->string('record_id', 128);
            $table->string('operation', 16)->default('reread');
            $table->primary(['lane_key', 'seq'], 'srch_dirty_pk');
            $table->unique(['lane_key', 'source', 'event_id', 'record_id'], 'srch_dirty_event_record_uq');
        });
    }

    public function down(): void
    {
        $this->drop('srch_dirty');
    }
};
