<?php

declare(strict_types=1);

namespace CoreX\Intl;

use CoreX\Context\Contracts\CurrentWorkScope;
use CoreX\Data\Contracts\DataScopeAuthorizer;
use CoreX\Intl\Currency\Contracts\CurrencyConverter;
use CoreX\Intl\Currency\Contracts\CurrencyMetadata;
use CoreX\Intl\Currency\Contracts\RateImporter;
use CoreX\Intl\Currency\Contracts\RateProvider;
use CoreX\Intl\Currency\Internal\BrickCurrencyConverter;
use CoreX\Intl\Currency\Internal\BrickCurrencyMetadata;
use CoreX\Intl\Currency\Internal\SqlRateImporter;
use CoreX\Intl\Currency\Internal\SqlRateProvider;
use CoreX\Intl\Formatting\Contracts\MoneyFormatter;
use CoreX\Intl\Formatting\Internal\PlainMoneyFormatter;
use CoreX\Intl\Internal\IntlOptions;
use CoreX\Intl\Territory\Contracts\DatasetImporter;
use CoreX\Intl\Territory\Contracts\GeographyProvider;
use CoreX\Intl\Territory\Internal\Reference\FixtureReferenceNormalizer;
use CoreX\Intl\Territory\Internal\Reference\ReferenceCursorCodec;
use CoreX\Intl\Territory\Internal\Reference\SqlDatasetImporter;
use CoreX\Intl\Territory\Internal\Reference\SqlGeographyProvider;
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
