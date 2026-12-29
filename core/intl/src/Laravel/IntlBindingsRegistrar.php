<?php

declare(strict_types=1);

namespace CoreX\Intl\Laravel;

use CoreX\Foundation\Contracts\ModuleReferences;
use CoreX\Intl\Internal\IntlModuleReferences;
use CoreX\Intl\Internal\IntlOptions;
use CoreX\Intl\Locale\Contracts\LocaleResolver;
use CoreX\Intl\Locale\Data\LocalePolicy;
use CoreX\Intl\Locale\Internal\Bcp47Validator;
use CoreX\Intl\Locale\Internal\DefaultLocaleResolver;
use CoreX\Intl\Locale\Internal\LocalePolicyBuilder;
use CoreX\Intl\Locale\Internal\RequestLocaleScope;
use CoreX\Intl\Locale\Laravel\LocalePortBindings;
use CoreX\Intl\Translation\Contracts\TranslationReader;
use CoreX\Intl\Translation\Internal\LaravelTranslationReader;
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
