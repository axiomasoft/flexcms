<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Console;

use Chatom\Schema\Exceptions\SchemaStateException;
use Chatom\Schema\Internal\Services\SchemaDoctor;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Illuminate\Console\Command;
use Packman\Attributes\Internal;

/**
 * Non-destructive only: records one step in the journal when its objects match exactly, or rewrites space_state when
 * the database matches a changed definition. Refuses (exit 1) with the differences otherwise.
 */
#[Internal]
final class SchemaRepairCommand extends Command
{
    protected $signature = 'chatom:schema:repair {--space= : Space id} {--component= : Component id} {--step= : Step id} {--accept-definition : Accept the current space definition}';

    protected $description = 'Record an applied chatom step or accept a changed space definition, after verifying the database';

    public function handle(SchemaDoctor $doctor, MigrationJournal $journal, SchemaStepRunner $runner): int
    {
        $space = (string) $this->option('space');

        try {
            if ($this->option('accept-definition')) {
                $doctor->acceptDefinition($space, $journal->ran());
                $this->components->info("Space [{$space}] now records its current definition.");

                return self::SUCCESS;
            }

            $migration = $doctor->repairStep($space, (string) $this->option('component'), (string) $this->option('step'), $journal->ran());
            $journal->record($migration);
            $runner->recordInRegistry($space, (string) $this->option('component'), (string) $this->option('step'));
            $this->components->info("Recorded [{$migration}] in the migrations journal.");

            return self::SUCCESS;
        } catch (SchemaStateException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
