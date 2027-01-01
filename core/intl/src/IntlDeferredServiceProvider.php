<?php

declare(strict_types=1);

namespace Flex\Intl;

use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Data\Contracts\DataScopeAuthorizer;
use Flex\Intl\Currency\Contracts\CurrencyConverter;
use Flex\Intl\Currency\Contracts\CurrencyMetadata;
use Flex\Intl\Currency\Contracts\RateImporter;
use Flex\Intl\Currency\Contracts\RateProvider;
use Flex\Intl\Currency\Internal\BrickCurrencyConverter;
use Flex\Intl\Currency\Internal\BrickCurrencyMetadata;
use Flex\Intl\Currency\Internal\SqlRateImporter;
use Flex\Intl\Currency\Internal\SqlRateProvider;
use Flex\Intl\Formatting\Contracts\MoneyFormatter;
use Flex\Intl\Formatting\Internal\PlainMoneyFormatter;
use Flex\Intl\Internal\FormattingOptions;
use Flex\Intl\Internal\MoneyOptions;
use Flex\Intl\Laravel\IntlReferenceRegistrar;
use Flex\Intl\Territory\Contracts\DatasetImporter;
use Flex\Intl\Territory\Contracts\GeographyProvider;
use Flex\Intl\Territory\Internal\Reference\FixtureReferenceNormalizer;
use Flex\Intl\Territory\Internal\Reference\ReferenceCursorCodec;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Support\DeferrableProvider;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Psr\Clock\ClockInterface;

/**
 * Deferred provider for heavy currency/money (brick/money) and territory datasets.
 */
#[Spi(kind: SpiKind::Call, since: '2.0')]
final class IntlDeferredServiceProvider extends ServiceProvider implements DeferrableProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->scoped(CurrencyMetadata::class, static fn (Application $app): CurrencyMetadata => new BrickCurrencyMetadata(
            metadataVersion: $app->make(MoneyOptions::class)->metadataVersion,
        ));
        $this->app->scoped(RateProvider::class, static fn (Application $app): RateProvider => new SqlRateProvider(
            connection: $app->make(DatabaseManager::class)->connection(),
        ));
        $this->app->scoped(RateImporter::class, static fn (Application $app): RateImporter => new SqlRateImporter(
            connection: $app->make(DatabaseManager::class)->connection(),
            authorizer: $app->make(DataScopeAuthorizer::class),
            current: $app->make(CurrentWorkScope::class),
            clock: $app->make(ClockInterface::class),
            batchLimit: $app->make(MoneyOptions::class)->batchLimit,
        ));
        $this->app->scoped(CurrencyConverter::class, BrickCurrencyConverter::class);
        $this->app->scoped(MoneyFormatter::class, static fn (Application $app): MoneyFormatter => new PlainMoneyFormatter(
            icuEnabled: $app->make(FormattingOptions::class)->icuEnabled,
        ));

        (new IntlReferenceRegistrar)->register($this->app);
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
