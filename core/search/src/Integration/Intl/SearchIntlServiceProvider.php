<?php

declare(strict_types=1);

namespace Flex\Search\Integration\Intl;

use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Intl\Locale\Contracts\LocaleValidation;
use Flex\Search\Integration\Intl\Contracts\LocalizedSearchValues;
use Flex\Search\Integration\Intl\Contracts\SavedViewLabelReader;
use Flex\Search\Integration\Intl\Internal\SearchIntlOptions;
use Flex\Search\Integration\Intl\Internal\SqlSavedViewLabelReader;
use Flex\Search\Integration\Intl\Projection\Internal\LocalizedFieldContributor;
use Flex\Search\Integration\Intl\Projection\Internal\LocalizedFieldProjector;
use Flex\Search\Projection\Contracts\SearchProjectionContributor;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class SearchIntlServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../../config/flex-search-intl.php', 'flex-search-intl');

        Configuration::bind($this->app, 'flex-search-intl', SearchIntlOptions::class, SearchIntlOptions::fromArray(...));

        if (! $this->app->make(SearchIntlOptions::class)->enabled) {
            return;
        }

        $this->app->scoped(SavedViewLabelReader::class, SqlSavedViewLabelReader::class);
        $this->app->scoped(LocalizedFieldContributor::class, static fn (Application $app): LocalizedFieldContributor => new LocalizedFieldContributor(
            projector: $app->make(LocalizedFieldProjector::class),
            locales: $app->make(LocaleValidation::class),
            source: $app->bound(LocalizedSearchValues::class) ? $app->make(LocalizedSearchValues::class) : null,
        ));
        $this->app->tag(LocalizedFieldContributor::class, SearchProjectionContributor::class);
    }

    public function boot(): void
    {
        $this->app->make(SearchIntlOptions::class);

        $this->publishes([
            __DIR__.'/../../../config/flex-search-intl.php' => config_path('flex-search-intl.php'),
        ], 'flex-search-intl-config');
    }
}
