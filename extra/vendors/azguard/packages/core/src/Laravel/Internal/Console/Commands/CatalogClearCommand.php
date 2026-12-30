<?php

declare(strict_types=1);

namespace AzGuard\Laravel\Internal\Console\Commands;

use AzGuard\Catalog\Internal\CatalogCache;
use AzGuard\Laravel\Console\CommandSupport;
use Illuminate\Console\Command;
use Override;
use Packman\Attributes\Internal;

/**
 * Removes the catalog cache; panels build their catalogs from their sources again.
 */
#[Internal]
final class CatalogClearCommand extends Command
{
    use CommandSupport;

    /** @var string */
    #[Override]
    protected $signature = 'azguard:catalog:clear';

    /** @var string */
    #[Override]
    protected $description = 'Remove the AzGuard permission catalog cache';

    public function handle(CatalogCache $cache): int
    {
        return $this->attempt(function () use ($cache): int {
            $cache->clear();

            $this->components->info('AzGuard catalog cache cleared.');

            return self::SUCCESS;
        });
    }
}
