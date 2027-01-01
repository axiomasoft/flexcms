<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use App\Composition\Capability;
use App\Composition\Compositions;
use App\Composition\Edition;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Intl\Currency\Contracts\CurrencyMetadata;
use Flex\Intl\Locale\Contracts\LocaleResolver;
use Flex\Intl\Locale\Data\LocaleInputs;
use Flex\Intl\Locale\Data\LocalePolicy;
use Flex\Intl\Territory\Contracts\GeographyProvider;
use Illuminate\Contracts\Config\Repository;
use Tenant\Enums\IsolationMode;
use Tests\Support\AssembledAppTestCase;

final class AssembledIntlLocaleTest extends AssembledAppTestCase
{
    protected function additionalProviders(): array
    {
        return array_values(array_diff(
            Compositions::providersFor(Edition::Cms, Capability::Intl),
            Compositions::providersFor(Edition::Cms),
        ));
    }

    protected function configureAssembledApplication(Repository $config): void
    {
        $config->set('flex-intl.reference.cursor_secret', bin2hex(random_bytes(32)));
    }

    public function test_the_intl_capability_includes_currency_and_geography_services(): void
    {
        self::assertInstanceOf(CurrencyMetadata::class, $this->app->make(CurrencyMetadata::class));
        self::assertInstanceOf(GeographyProvider::class, $this->app->make(GeographyProvider::class));
    }

    public function test_locale_context_is_removed_and_locale_resolver_follows_execution_context(): void
    {
        $this->enterSite($this->siteId);

        self::assertFalse(class_exists('Flex\\Intl\\Locale\\LocaleContext'));
        self::assertFalse($this->app->bound('Flex\\Intl\\Locale\\LocaleContext'));

        $resolver = $this->app->make(LocaleResolver::class);
        $policy = $this->app->make(LocalePolicy::class);

        $ruCtx = $this->app->make(ExecutionContext::class);
        self::assertSame('ru', $ruCtx->locale);
        $ruResolution = $resolver->resolve(
            new LocaleInputs(
                projectedUserTag: $ruCtx->locale,
                accountSettingsTag: null,
                requestContextKey: 'site:'.$ruCtx->scope->scopeId,
            ),
            $policy,
        );
        self::assertSame('ru', $ruResolution->used);
        self::assertSame('user', $ruResolution->origin);
        self::assertFalse($ruResolution->wasFallback);

        // Switching ExecutionContext::$locale updates resolution dynamically (no fixed 'en' singleton).
        $this->app->make(ContextStateHolder::class)->bind(new ExecutionContext(
            installationId: $this->installationId,
            tenantId: $this->installationId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($this->installationId, 'site', $this->siteId),
            locale: 'en-US',
            channel: 'web',
            restoreEpoch: str_repeat('0', 64),
            appId: ExecutionContext::defaultAppIdForInstallation($this->installationId),
        ));
        $enCtx = $this->app->make(ExecutionContext::class);
        $enResolution = $resolver->resolve(
            new LocaleInputs(
                projectedUserTag: $enCtx->locale,
                accountSettingsTag: null,
                requestContextKey: 'site:'.$enCtx->scope->scopeId,
            ),
            $policy,
        );
        self::assertSame('en-US', $enResolution->used);
        self::assertFalse($enResolution->wasFallback);
    }
}
