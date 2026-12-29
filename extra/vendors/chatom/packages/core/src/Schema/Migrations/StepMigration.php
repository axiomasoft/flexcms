<?php

declare(strict_types=1);

namespace Chatom\Schema\Migrations;

use Chatom\Schema\Internal\Console\MigrationJournal;
use Chatom\Schema\Internal\Services\SchemaNames;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Illuminate\Container\Container;
use Illuminate\Database\Migrations\Migration;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Base of every generated chatom migration: one (space × component × step). The file only names them; the schema lives
 * in the step class, and the migrator runs it on the space connection (in a transaction on PostgreSQL).
 *
 *     return new class extends StepMigration
 *     {
 *         protected string $space = 'crm';
 *         protected string $component = 'core';
 *         protected string $step = '2026_10_01_000002_create_channels';
 *     };
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
abstract class StepMigration extends Migration
{
    protected string $space = '';

    protected string $component = '';

    protected string $step = '';

    public function getConnection(): ?string
    {
        return $this->runner()->connectionFor($this->space);
    }

    public function up(): void
    {
        $this->runner()->up($this->space, $this->component, $this->step);

        // Steps that ran before the registry table existed are added when the registry itself is created.
        if ($this->component === SchemaStepRunner::REGISTRY_COMPONENT) {
            $this->runner()->reconcileRegistry(Container::getInstance()->make(MigrationJournal::class)->ran());
        }

        $this->runner()->recordInRegistry($this->space, $this->component, $this->step);
    }

    public function down(): void
    {
        $this->runner()->down($this->space, $this->component, $this->step);
        $this->runner()->forgetInRegistry(SchemaNames::migration(SchemaNames::spaceSlug($this->space), $this->component, $this->step));
    }

    private function runner(): SchemaStepRunner
    {
        return Container::getInstance()->make(SchemaStepRunner::class);
    }
}
