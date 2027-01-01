<?php

declare(strict_types=1);

namespace Flex\Intl\Laravel;

use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Foundation\Foundation\Contracts\ModuleReferences;
use Flex\Intl\Internal\FormattingSection;
use Flex\Intl\Internal\IntlModuleReferences;
use Flex\Intl\Internal\LocaleOptions;
use Flex\Intl\Internal\LocaleSection;
use Flex\Intl\Internal\MoneySection;
use Flex\Intl\Internal\ReferenceSection;
use Flex\Intl\Locale\Contracts\LocaleResolver;
use Flex\Intl\Locale\Data\LocalePolicy;
use Flex\Intl\Locale\Internal\Bcp47Validator;
use Flex\Intl\Locale\Internal\DefaultLocaleResolver;
use Flex\Intl\Locale\Internal\RequestLocaleScope;
use Flex\Intl\Locale\Laravel\LocalePortBindings;
use Flex\Intl\Translation\Contracts\TranslationReader;
use Flex\Intl\Translation\Internal\LaravelTranslationReader;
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

        Configuration::group($app, 'flex-intl', new LocaleSection, new MoneySection, new ReferenceSection, new FormattingSection);
        $app->singleton(LocalePolicy::class, static fn (Application $app): LocalePolicy => $app->make(LocaleOptions::class)->policy);
        $app->singleton(Bcp47Validator::class, static fn (Application $app): Bcp47Validator => new Bcp47Validator(
            supportedTags: $app->make(LocalePolicy::class)->supportedTags,
            maxTagLength: $app->make(LocaleOptions::class)->maxTagLength,
        ));
        $app->scoped(LocaleResolver::class, DefaultLocaleResolver::class);
        $app->scoped(TranslationReader::class, LaravelTranslationReader::class);
        $app->scoped(RequestLocaleScope::class);
    }

    #[Override]
    public function boot(Application $app): void
    {
        $app->make(LocalePolicy::class);
    }
}
