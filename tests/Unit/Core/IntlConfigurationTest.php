<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use Flex\Intl\IntlServiceProvider;
use Flex\Intl\Locale\Data\LocalePolicy;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Packman\Config\Exceptions\InvalidConfiguration;
use PHPUnit\Framework\TestCase;

final class IntlConfigurationTest extends TestCase
{
    public function test_unsupported_locales_and_mistyped_options_are_reported_together_without_secrets(): void
    {
        $previous = Container::getInstance();
        $secret = bin2hex(random_bytes(32));
        try {
            $app = new Application(dirname(__DIR__, 3));
            $app->instance('config', new Repository(['flex-intl' => [
                'locale' => ['app_tag' => 'de', 'explicit_fallback_tags' => ['fr']],
                'reference' => ['cursor_secret' => $secret, 'providers' => []],
                'money' => ['batch_limit' => 0],
            ]]));
            $provider = new IntlServiceProvider($app);
            $provider->register();
            $app->make(LocalePolicy::class);
            self::fail('Expected invalid options before serving a locale.');
        } catch (InvalidConfiguration $error) {
            foreach (['locale.app_tag', 'locale.explicit_fallback_tags', 'reference.providers', 'money.batch_limit'] as $path) {
                self::assertStringContainsString('flex-intl.'.$path, $error->getMessage());
            }
            self::assertStringNotContainsString($secret, $error->getMessage());
        } finally {
            Container::setInstance($previous);
        }
    }

    public function test_optional_intl_has_no_usable_cursor_secret_by_default(): void
    {
        $previous = Container::getInstance();
        try {
            $app = new Application(dirname(__DIR__, 3));
            $app->instance('config', new Repository(['flex-intl' => ['reference' => ['cursor_secret' => null]]]));
            $provider = new IntlServiceProvider($app);
            $provider->register();

            $this->expectException(InvalidConfiguration::class);
            $this->expectExceptionMessage('FLEX_INTL_CURSOR_SECRET');
            $provider->boot();
        } finally {
            Container::setInstance($previous);
        }
    }
}
