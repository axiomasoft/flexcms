<?php

declare(strict_types=1);

namespace FlexCMS\Intl;

use FlexCMS\Foundation\Context\Contracts\CurrentWorkScope;
use FlexCMS\Foundation\Data\Contracts\DataScopeAuthorizer;
use FlexCMS\Intl\Currency\Contracts\CurrencyConverter;
use FlexCMS\Intl\Currency\Contracts\CurrencyMetadata;
use FlexCMS\Intl\Currency\Contracts\RateImporter;
use FlexCMS\Intl\Currency\Contracts\RateProvider;
use FlexCMS\Intl\Currency\Internal\BrickCurrencyConverter;
use FlexCMS\Intl\Currency\Internal\BrickCurrencyMetadata;
use FlexCMS\Intl\Currency\Internal\SqlRateImporter;
use FlexCMS\Intl\Currency\Internal\SqlRateProvider;
use FlexCMS\Intl\Formatting\Contracts\MoneyFormatter;
use FlexCMS\Intl\Formatting\Internal\PlainMoneyFormatter;
use FlexCMS\Intl\Internal\IntlOptions;
use FlexCMS\Intl\Territory\Contracts\DatasetImporter;
use FlexCMS\Intl\Territory\Contracts\GeographyProvider;
use FlexCMS\Intl\Territory\Internal\Reference\FixtureReferenceNormalizer;
use FlexCMS\Intl\Territory\Internal\Reference\ReferenceCursorCodec;
use FlexCMS\Intl\Territory\Internal\Reference\SqlDatasetImporter;
use FlexCMS\Intl\Territory\Internal\Reference\SqlGeographyProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Support\DeferrableProvider;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use Override;
use Psr\Clock\ClockInterface;

/**
 * Deferred provider for heavy currency/money (brick/money) and territory datasets (K02 / P03).
 */
final class IntlDeferredServiceProvider extends ServiceProvider implements DeferrableProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->scoped(CurrencyMetadata::class, static fn (Application $app): CurrencyMetadata => new BrickCurrencyMetadata(
            metadataVersion: $app->make(IntlOptions::class)->moneyMetadataVersion,
        ));
        $this->app->scoped(RateProvider::class, static fn (Application $app): RateProvider => new SqlRateProvider(
            connection: $app->make(DatabaseManager::class)->connection(),
        ));
        $this->app->scoped(RateImporter::class, static fn (Application $app): RateImporter => new SqlRateImporter(
            connection: $app->make(DatabaseManager::class)->connection(),
            authorizer: $app->make(DataScopeAuthorizer::class),
            current: $app->make(CurrentWorkScope::class),
            clock: $app->make(ClockInterface::class),
            batchLimit: $app->make(IntlOptions::class)->moneyBatchLimit,
        ));
        $this->app->scoped(CurrencyConverter::class, BrickCurrencyConverter::class);
        $this->app->scoped(MoneyFormatter::class, static fn (Application $app): MoneyFormatter => new PlainMoneyFormatter(
            icuEnabled: $app->make(IntlOptions::class)->formattingIcuEnabled,
        ));

        $this->app->scoped(FixtureReferenceNormalizer::class);
        $this->app->scoped(ReferenceCursorCodec::class, static fn (Application $app): ReferenceCursorCodec => new ReferenceCursorCodec(
            secret: $app->make(IntlOptions::class)->referenceCursorSecret->reveal(),
        ));
        $this->app->scoped(GeographyProvider::class, static fn (Application $app): SqlGeographyProvider => new SqlGeographyProvider(
            connection: $app->make(Connection::class),
            datasetKey: $app->make(IntlOptions::class)->referenceDatasetKey,
            normalizer: $app->make(FixtureReferenceNormalizer::class),
            cursors: $app->make(ReferenceCursorCodec::class),
        ));
        $this->app->scoped(DatasetImporter::class, static fn (Application $app): SqlDatasetImporter => new SqlDatasetImporter(
            connection: $app->make(Connection::class),
            datasetKey: $app->make(IntlOptions::class)->referenceDatasetKey,
            normalizer: $app->make(FixtureReferenceNormalizer::class),
            authorizer: $app->make(DataScopeAuthorizer::class),
            current: $app->make(CurrentWorkScope::class),
            clock: $app->make(ClockInterface::class),
        ));
    }

    /**
     * @return list<class-string>
     */
    #[Override]
    public function provides(): array
    {
        return [
            CurrencyMetadata::class,
            RateProvider::class,
            RateImporter::class,
            CurrencyConverter::class,
            MoneyFormatter::class,
            FixtureReferenceNormalizer::class,
            ReferenceCursorCodec::class,
            GeographyProvider::class,
            DatasetImporter::class,
        ];
    }
}
