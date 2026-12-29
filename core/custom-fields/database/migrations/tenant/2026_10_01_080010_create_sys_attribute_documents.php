<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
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
        $this->create('sys_attribute_documents', function (Blueprint $table): void {
            $table->string('account_id', 128);
            $table->string('account_incarnation', 128);
            $table->string('workspace_scope', 140);
            $table->uuid('scope_id');
            $table->string('entity', 128);
            $table->string('record_id', 128);
            $table->string('visibility', 16)->default('internal');
            $table->boolean('searchable')->default(false);
            $table->jsonb('slots');
            $table->jsonb('values_json')->default('{}');
            $table->char('document_revision', 64);
            $table->primary(['account_id', 'account_incarnation', 'workspace_scope', 'entity', 'record_id'], 'sys_attribute_documents_pk');
        });

        DB::statement("ALTER TABLE sys_attribute_documents ADD CONSTRAINT sys_attribute_documents_visibility_ck CHECK (visibility IN ('public','internal','admin_only','secret'))");
        DB::statement('CREATE INDEX sys_attribute_documents_data_gin ON sys_attribute_documents USING gin (values_json jsonb_path_ops)');
    }

    public function down(): void
    {
        $this->drop('sys_attribute_documents');
    }
};
