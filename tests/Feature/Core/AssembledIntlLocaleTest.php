<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Intl\IntlDeferredServiceProvider;
use Flex\Intl\IntlServiceProvider;
use Flex\Intl\Locale\Contracts\LocaleResolver;
use Flex\Intl\Locale\Data\LocaleInputs;
use Flex\Intl\Locale\Data\LocalePolicy;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Tenant\Enums\IsolationMode;
use Tests\Support\AssembledAppTestCase;
use Tests\Support\TestEnvironment;

final class AssembledIntlLocaleTest extends AssembledAppTestCase
{
    public function createApplication(): Application
    {
        $root = dirname(__DIR__, 3);
        /** @var Application $app */
        $app = require $root.'/bootstrap/app.php';
        $app->afterBootstrapping(RegisterProviders::class, static function (Application $booting): void {
            $booting->register(IntlServiceProvider::class);
            $booting->register(IntlDeferredServiceProvider::class);
        });
        $app->make(Kernel::class)->bootstrap();
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('t', 32)));
        $app['config']->set('cache.default', 'array');
        $app['config']->set('database.default', 'pgsql');
        $app['config']->set('database.connections.pgsql', ['search_path' => self::SCHEMA] + TestEnvironment::pgConnectionConfig());

        return $app;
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
