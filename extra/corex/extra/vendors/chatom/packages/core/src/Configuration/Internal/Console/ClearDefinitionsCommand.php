<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Console;

use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Illuminate\Console\Command;
use Packman\Attributes\Internal;
use Symfony\Component\Console\Attribute\AsCommand;

/** Registered with ServiceProvider::optimizes(), so `php artisan optimize:clear` runs it. */
#[AsCommand(name: 'chatom:clear')]
#[Internal]
final class ClearDefinitionsCommand extends Command
{
    protected $signature = 'chatom:clear';

    protected $description = 'Remove the cached chatom definitions';

    public function handle(DefinitionsLoader $loader): int
    {
        $path = $loader->cache()->path();

        if (! $loader->cache()->clear()) {
            $this->components->error("Cannot remove {$path}.");

            return self::FAILURE;
        }
        $this->components->info('chatom definitions cache cleared.');

        return self::SUCCESS;
    }
}
