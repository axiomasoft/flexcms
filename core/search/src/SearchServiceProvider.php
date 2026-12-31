<?php

declare(strict_types=1);

namespace Flex\Search;

use Flex\Search\Errors\Internal\PackageProblemDefinitions;
use Flex\Search\Index\Laravel\IndexBindings;
use Flex\Search\Internal\SearchManager;
use Flex\Search\Internal\SearchOptions;
use Flex\Search\Internal\SearchSchemaSets;
use Flex\Search\Internal\Support\SearchConfigSection;
use Flex\Search\Laravel\SearchPortBindings;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Contracts\ConfigReportSectionInterface as ConfigReportSection;
use Packman\Errors\Laravel\ProblemDefinitions;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class SearchServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->tag([SearchSchemaSets::class], SchemaSetProvider::class);

        ProblemDefinitions::register(app: $this->app, composerManifest: __DIR__.'/../composer.json', provider: PackageProblemDefinitions::class);

        $this->app->tag([SearchConfigSection::class], ConfigReportSection::class);

        $this->mergeConfigFrom(__DIR__.'/../config/corex-search.php', 'corex-search');

        $this->app->singleton(SearchOptions::class, static fn (Application $app): SearchOptions => SearchOptions::fromArray(
            (array) $app->make(Repository::class)->get('corex-search', []),
        ));

        $this->app->singleton(SearchManager::class);

        SearchPortBindings::register($this->app);
        IndexBindings::register($this->app);

    }

    public function boot(): void
    {
        $this->app->make(SearchOptions::class);
    }
}
