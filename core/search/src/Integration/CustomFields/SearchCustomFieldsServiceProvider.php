<?php

declare(strict_types=1);

namespace Flex\Search\Integration\CustomFields;

use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Search\Integration\CustomFields\Invalidation\Contracts\FieldSearchSubscriber;
use Flex\Search\Integration\CustomFields\Invalidation\Internal\CommittedFieldSearchSubscriber;
use Flex\Search\Integration\CustomFields\Laravel\SearchCustomFieldsOptions;
use Flex\Search\Integration\CustomFields\Projection\Internal\FieldProjectionContributor;
use Flex\Search\Projection\Contracts\SearchProjectionContributor;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
final class SearchCustomFieldsServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $file = __DIR__.'/../../../config/flex-search-custom-fields.php';
        $this->mergeConfigFrom($file, 'flex-search-custom-fields');
        Configuration::bind($this->app, 'flex-search-custom-fields', SearchCustomFieldsOptions::class, SearchCustomFieldsOptions::fromArray(...));
        $options = $this->app->make(SearchCustomFieldsOptions::class);

        if ($options->enabled) {
            $this->app->scoped(FieldSearchSubscriber::class, CommittedFieldSearchSubscriber::class);
            $this->app->scoped(FieldProjectionContributor::class);
            $this->app->tag(FieldProjectionContributor::class, SearchProjectionContributor::class);
        }

        $this->publishes([$file => $this->app->configPath('flex-search-custom-fields.php')], 'flex-search-custom-fields-config');
    }
}
