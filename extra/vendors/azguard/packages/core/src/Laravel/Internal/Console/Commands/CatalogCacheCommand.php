<?php

declare(strict_types=1);

namespace AzGuard\Laravel\Internal\Console\Commands;

use AzGuard\Catalog\Internal\CatalogCache;
use AzGuard\Laravel\Console\CommandSupport;
use AzGuard\Panels\Internal\PanelRegistry;
use Illuminate\Console\Command;
use Override;
use Packman\Attributes\Internal;

/**
 * Builds the static catalogs of all panels from their sources and writes them to the catalog cache.
 */
#[Internal]
final class CatalogCacheCommand extends Command
{
    use CommandSupport;

    /** @var string */
    #[Override]
    protected $signature = 'azguard:catalog:cache';

    /** @var string */
    #[Override]
    protected $description = 'Cache the static permission catalogs of all AzGuard panels';

    public function handle(PanelRegistry $registry, CatalogCache $cache): int
    {
        return $this->attempt(function () use ($registry, $cache): int {
            $cache->write($registry->buildId(), $registry->snapshot());

            $this->components->info('AzGuard catalogs cached to '.$cache->path().'.');

            return self::SUCCESS;
        });
    }
}
