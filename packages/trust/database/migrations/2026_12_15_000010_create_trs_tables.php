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
            throw new LogicException('trust_requires_pgsql');
        }

        $this->create('trs_trust_roots', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->string('kid', 64)->collation('C');
            $table->string('purpose', 32)->collation('C');
            $table->char('public_key_hex', 64);
            $table->string('status', 16);
            $table->timestampTz('not_before', 6);
            $table->timestampTz('not_after', 6)->nullable();
            $table->timestampTz('created_at', 6);
            $table->primary(['installation_id', 'kid'], 'trs_trust_roots_pk');
        });
        $this->check(
            'trs_trust_roots',
            'valid',
            "purpose IN ('release', 'entitlement', 'catalog', 'data_package', 'root_rotation') "
            ."AND status IN ('active', 'retiring', 'revoked') "
            ."AND public_key_hex ~ '^[0-9a-f]{64}$'",
        );

        $this->create('trs_sequences', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->string('stream', 64)->collation('C');
            $table->string('issuer', 64)->collation('C');
            $table->bigInteger('floor_sequence')->default(0);
            $table->char('last_digest', 64)->nullable();
            $table->timestampTz('updated_at', 6);
            $table->primary(['installation_id', 'stream', 'issuer'], 'trs_sequences_pk');
        });
        $this->check(
            'trs_sequences',
            'valid',
            'floor_sequence >= 0 '
            ."AND ((floor_sequence = 0 AND last_digest IS NULL) OR (floor_sequence > 0 AND last_digest IS NOT NULL AND last_digest ~ '^[0-9a-f]{64}$'))",
        );

        $this->create('trs_receipts', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->string('issuer', 64)->collation('C');
            $table->bigInteger('sequence');
            $table->uuid('receipt_id');
            $table->string('stream', 64)->collation('C');
            $table->char('envelope_digest', 64);
            $table->char('payload_digest', 64);
            $table->timestampTz('applied_at', 6);
            $table->primary(['installation_id', 'issuer', 'sequence'], 'trs_receipts_pk');
            $table->unique(['installation_id', 'issuer', 'receipt_id'], 'trs_receipts_id_uq');
        });
        $this->check(
            'trs_receipts',
            'valid',
            "sequence > 0 AND envelope_digest ~ '^[0-9a-f]{64}$' AND payload_digest ~ '^[0-9a-f]{64}$'",
        );
    }
};
