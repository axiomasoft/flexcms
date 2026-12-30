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
            throw new LogicException('system_requires_pgsql');
        }

        $this->create('sys_installations', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->string('edition', 32)->collation('C');
            $table->uuid('activation_id');
            $table->string('deployment_id', 128)->collation('C');
            $table->string('account_id', 128)->collation('C');
            $table->string('binding_id', 128)->collation('C');
            $table->bigInteger('binding_generation');
            $table->string('account_incarnation', 128)->collation('C');
            $table->char('restore_epoch', 64);
            $table->string('desired_release', 128)->collation('C');
            $table->string('active_release', 128)->collation('C')->nullable();
            $table->string('stage', 16);
            $table->bigInteger('restriction_position')->default(0);
            $table->char('restriction_digest', 64)->nullable();
            $table->timestampTz('updated_at', 6);
            $table->primary(['installation_id'], 'sys_installations_pk');
        });
        $this->check(
            'sys_installations',
            'ck',
            "edition IN ('cms', 'store', 'store-enterprise', 'agency') "
            .'AND binding_generation >= 1 '
            ."AND restore_epoch ~ '^[0-9a-f]{64}$' "
            ."AND stage IN ('installing', 'validating', 'ready', 'recovering') "
            ."AND (stage <> 'ready' OR active_release IS NOT DISTINCT FROM desired_release) "
            .'AND ((restriction_position = 0 AND restriction_digest IS NULL) '
            ."OR (restriction_position > 0 AND restriction_digest ~ '^[0-9a-f]{64}$'))",
        );
        $db->statement('CREATE UNIQUE INDEX sys_installations_singleton_uq ON sys_installations ((true))');

        $this->create('sys_restrictions', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->bigInteger('position');
            $table->uuid('change_id');
            $table->string('phase', 16);
            $table->string('owner', 64)->collation('C');
            $table->string('target_ref', 256)->collation('C');
            $table->char('entry_digest', 64);
            $table->timestampTz('applied_at', 6);
            $table->primary(['installation_id', 'position'], 'sys_restrictions_pk');
            $table->unique(['installation_id', 'change_id', 'phase'], 'sys_restrictions_change_phase_uq');
        });
        $this->check(
            'sys_restrictions',
            'ck',
            "position > 0 AND phase IN ('intent', 'confirmed') AND entry_digest ~ '^[0-9a-f]{64}$'",
        );
    }
};
