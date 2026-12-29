<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Console;

use Chatom\Repair\Internal\Services\RestoreRehearsal;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/**
 * REC-RESTORE inventory. Refuses the space connection. Never runs down().
 */
#[Internal]
final class RestoreRehearseCommand extends Command
{
    protected $signature = 'chatom:restore-rehearse
        {--database= : Disposable connection name}
        {--space=default : Space whose live connection is refused}';

    protected $description = 'Inventory a disposable restore target; never migrates down';

    public function handle(RestoreRehearsal $rehearsal, SpaceRegistry $spaces): int
    {
        $name = (string) $this->option('database');

        if ($name === '') {
            $this->components->error('Pass --database with a disposable connection.');

            return self::FAILURE;
        }

        try {
            $rehearsal->assertDisposable(
                space: $spaces->get((string) $this->option('space')),
                connection: DB::connection($name),
            );
        } catch (InvalidArgumentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line(json_encode(
            $rehearsal->inventory(DB::connection($name)),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ));

        return self::SUCCESS;
    }
}
