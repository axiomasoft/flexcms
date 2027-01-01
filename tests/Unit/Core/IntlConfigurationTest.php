<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use Flex\Intl\IntlServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Packman\Config\Exceptions\InvalidConfiguration;
use PHPUnit\Framework\TestCase;

final class IntlConfigurationTest extends TestCase
{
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
