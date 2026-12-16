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
            throw new LogicException('delivery_requires_pgsql');
        }

        $this->create('dlv_installations', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->string('profile', 8);
            $table->uuid('activation_id');
            $table->string('deployment_id', 128);
            $table->string('account_id', 128);
            $table->string('binding_id', 128);
            $table->bigInteger('binding_generation');
            $table->string('account_incarnation', 128);
            $table->string('restore_epoch', 64);
            $table->string('desired_release', 128);
            $table->string('active_release', 128)->nullable();
            $table->string('stage', 16);
            $table->bigInteger('restriction_position')->default(0);
            $table->string('restriction_digest', 64)->nullable();
            $table->primary(['installation_id'], 'dlv_installations_pk');
        });

        $this->check('dlv_installations', 'profile', "profile IN ('cms','store')");
        $this->check(
            'dlv_installations',
            'binding',
            "binding_generation >= 1 AND octet_length(account_id) BETWEEN 1 AND 128 "
            ."AND account_id !~ '[[:cntrl:]]' "
            ."AND deployment_id COLLATE \"C\" ~ '^[A-Za-z0-9][A-Za-z0-9._:/-]{0,127}$' "
            ."AND binding_id COLLATE \"C\" ~ '^[A-Za-z0-9][A-Za-z0-9._:/-]{0,127}$' "
            ."AND account_incarnation COLLATE \"C\" ~ '^[A-Za-z0-9][A-Za-z0-9._:/-]{0,127}$' "
            ."AND position('://' IN deployment_id) = 0 AND position('://' IN binding_id) = 0 "
            ."AND position('://' IN account_incarnation) = 0",
        );
        $this->check(
            'dlv_installations',
            'phase',
            "restore_epoch ~ '^[0-9a-f]{64}$' AND stage IN ('installing','validating','ready','recovering') "
            ."AND (stage <> 'ready' OR active_release IS NOT DISTINCT FROM desired_release) "
            ."AND btrim(desired_release) <> '' "
            ."AND (active_release IS NULL OR btrim(active_release) <> '')",
        );
        $this->check(
            'dlv_installations',
            'cursor',
            '(restriction_position = 0 AND restriction_digest IS NULL) OR '
            ."(restriction_position > 0 AND restriction_digest IS NOT NULL AND restriction_digest ~ '^[0-9a-f]{64}$')",
        );
        $db->statement('CREATE UNIQUE INDEX dlv_installations_singleton_uq ON dlv_installations ((true))');

        $this->create('dlv_steps', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('operation_id');
            $table->string('step', 96);
            $table->uuid('site_id')->nullable();
            $table->string('input_hash', 64);
            $table->integer('attempt');
            $table->string('stage', 16);
            $table->string('postcondition_digest', 64)->nullable();
            $table->jsonb('result_refs')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestampTz('updated_at', 6);
            $table->primary(['installation_id', 'operation_id', 'step'], 'dlv_steps_pk');
            $table->foreign(['installation_id'], 'dlv_steps_installation_id_fk')
                ->references(['installation_id'])
                ->on('dlv_installations')
                ->restrictOnDelete();
        });
        $this->check('dlv_steps', 'input', "attempt > 0 AND btrim(step) <> '' AND input_hash ~ '^[0-9a-f]{64}$'");
        $this->check(
            'dlv_steps',
            'outcome',
            "(stage = 'done' AND postcondition_digest IS NOT NULL AND postcondition_digest ~ '^[0-9a-f]{64}$' "
            ."AND result_refs IS NOT NULL AND jsonb_typeof(result_refs) = 'object' AND error_code IS NULL) "
            ."OR (stage IN ('started','failed') AND postcondition_digest IS NULL AND result_refs IS NULL "
            ."AND (stage = 'failed') = (error_code IS NOT NULL))",
        );
        $db->statement("CREATE INDEX dlv_steps_installation_id_updated_at_ix ON dlv_steps (installation_id, updated_at) WHERE stage <> 'done'");

        $this->create('dlv_receipts', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->string('issuer', 128);
            $table->bigInteger('sequence');
            $table->string('receipt_id', 128);
            $table->string('receipt_digest', 64);
            $table->timestampTz('verified_at', 6);
            $table->primary(['installation_id', 'issuer', 'sequence'], 'dlv_receipts_pk');
            $table->unique(['installation_id', 'issuer', 'receipt_id'], 'dlv_receipts_installation_id_issuer_receipt_id_uq');
            $table->foreign(['installation_id'], 'dlv_receipts_installation_id_fk')
                ->references(['installation_id'])
                ->on('dlv_installations')
                ->restrictOnDelete();
        });
        $this->check('dlv_receipts', 'valid', "sequence >= 1 AND issuer <> '' AND receipt_id <> '' AND receipt_digest ~ '^[0-9a-f]{64}$'");
    }
};
