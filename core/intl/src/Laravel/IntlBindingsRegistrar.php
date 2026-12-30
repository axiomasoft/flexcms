<?php

declare(strict_types=1);

namespace FlexCMS\Intl\Laravel;

use FlexCMS\Foundation\Foundation\Contracts\ModuleReferences;
use FlexCMS\Intl\Internal\IntlModuleReferences;
use FlexCMS\Intl\Internal\IntlOptions;
use FlexCMS\Intl\Locale\Contracts\LocaleResolver;
use FlexCMS\Intl\Locale\Data\LocalePolicy;
use FlexCMS\Intl\Locale\Internal\Bcp47Validator;
use FlexCMS\Intl\Locale\Internal\DefaultLocaleResolver;
use FlexCMS\Intl\Locale\Internal\LocalePolicyBuilder;
use FlexCMS\Intl\Locale\Internal\RequestLocaleScope;
use FlexCMS\Intl\Locale\Laravel\LocalePortBindings;
use FlexCMS\Intl\Translation\Contracts\TranslationReader;
use FlexCMS\Intl\Translation\Internal\LaravelTranslationReader;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;

/**
 * Eager bindings for locale resolution and fallback only.
 * Heavy currency/money (brick/money) and territory bindings live in IntlDeferredServiceProvider.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class IntlBindingsRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $app->scoped(IntlModuleReferences::class);
        $app->tag(IntlModuleReferences::class, ModuleReferences::class);

        LocalePortBindings::register($app);

        $app->singleton(IntlOptions::class, static fn (Application $app): IntlOptions => IntlOptions::fromArray(
            (array) $app->make(Repository::class)->get('corex-intl', []),
        ));
        $app->scoped(LocalePolicy::class, static fn (Application $app): LocalePolicy => (new LocalePolicyBuilder)->build(config: $app->make(IntlOptions::class)->localePolicyConfig()));
        $app->scoped(Bcp47Validator::class, static fn (Application $app): Bcp47Validator => new Bcp47Validator(
            supportedTags: $app->make(LocalePolicy::class)->supportedTags,
            maxTagLength: $app->make(IntlOptions::class)->localeMaxTagLength,
        ));
        $app->scoped(LocaleResolver::class, DefaultLocaleResolver::class);
        $app->scoped(TranslationReader::class, LaravelTranslationReader::class);
        $app->scoped(RequestLocaleScope::class);
    }

    #[Override]
    public function boot(Application $app): void
    {
        $app->make(IntlOptions::class);
    }
}
