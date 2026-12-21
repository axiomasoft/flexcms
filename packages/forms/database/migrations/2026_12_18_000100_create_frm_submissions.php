<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Packman\Schema\Laravel\PackmanMigration;

return new class extends PackmanMigration {
    protected function hasTables(): bool { return false; }

    public function up(): void
    {
        $this->create('frm_submissions', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->string('page_id', 191);
            $table->string('form_id', 96);
            $table->string('sender_hash', 64);
            $table->string('operation_key', 64);
            $table->string('input_hash', 64);
            $table->uuid('receipt');
            $table->text('body')->nullable();
            $table->string('reply', 254)->nullable();
            $table->timestampTz('created_at', 6);
            $table->primary(['installation_id', 'site_id', 'page_id', 'form_id', 'sender_hash', 'operation_key'], 'frm_submissions_pk');
        });
    }

    public function down(): void { $this->drop('frm_submissions'); }
};
