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
        $db = $this->db();
        if ($db->getDriverName() !== 'pgsql') {
            throw new LogicException('identity_requires_pgsql');
        }

        $this->create('idn_agent_tokens', function (Blueprint $table): void {
            $table->uuid('id');
            $table->uuid('installation_id');
            $table->uuid('user_id');
            $table->string('agent_client_id', 128)->collation('C');
            $table->string('name', 160);
            $table->char('token_hash', 64)->collation('C');
            $table->jsonb('abilities')->default('["*"]');
            $table->timestampTz('expires_at', 6)->nullable();
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
            $table->primary(['id'], 'idn_agent_tokens_pk');
            $table->unique(['token_hash'], 'idn_agent_tokens_hash_uq');
            $table->index(['installation_id', 'user_id'], 'idn_agent_tokens_user_idx');
            $table->foreign(['user_id'], 'idn_agent_tokens_user_fk')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();
        });
        $this->check(
            'idn_agent_tokens',
            'ck',
            "btrim(agent_client_id) <> '' AND token_hash ~ '^[0-9a-f]{64}$' AND (jsonb_typeof(abilities) = 'array') IS TRUE",
        );
    }

    public function down(): void
    {
        $this->drop('idn_agent_tokens');
    }
};
