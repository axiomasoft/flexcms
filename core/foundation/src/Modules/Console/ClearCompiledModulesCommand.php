<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Console;

use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Illuminate\Console\Command;

/**
 * Clears the compiled offline module registry artifact.
 */
final class ClearCompiledModulesCommand extends Command
{
    #[\Override]
    protected $signature = 'flex:modules:clear';

    #[\Override]
    protected $description = 'Remove the compiled offline module registry cache file.';

    public function handle(CompiledRegistryStore $store): int
    {
        $store->clear();
        $this->info('Cleared compiled module registry: '.$store->path());

        return self::SUCCESS;
    }
}
