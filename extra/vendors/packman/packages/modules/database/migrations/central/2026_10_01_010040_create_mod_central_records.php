<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Packman\Schema\Laravel\PackmanMigration;

// Central DDL is platform-managed. No tenant lifecycle or purge ordering lives here.
return new class extends PackmanMigration
{
    public function up(): void
    {
        Schema::create('mod_central_records', static function (Blueprint $table): void {
            $table->string('module_name', 190);
            $table->string('record_type', 40);
            $table->string('reference', 255);
            $table->jsonb('meta')->default('{}');
            $table->timestampTz('created_at', precision: 6)->useCurrent();
            $table->timestampTz('updated_at', precision: 6)->useCurrent();
            $table->primary(['module_name', 'record_type', 'reference']);
        });

        Schema::getConnection()->statement('ALTER TABLE mod_central_records RENAME CONSTRAINT mod_central_records_pkey TO mod_central_records_pk');
        Schema::getConnection()->statement("ALTER TABLE mod_central_records ADD CONSTRAINT mod_central_records_type_ck CHECK (record_type IN ('table','column','index'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('mod_central_records');
    }
};
