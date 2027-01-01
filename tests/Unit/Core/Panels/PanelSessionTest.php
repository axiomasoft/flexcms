<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Panels;

use Flex\Panels\Data\PanelSession;
use Flex\Panels\Http\Middleware\UsePanelSessionCookie;
use Illuminate\Config\Repository;
use Illuminate\Http\Request;
use Packman\Config\Exceptions\InvalidConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class PanelSessionTest extends TestCase
{
    public function test_the_panel_restores_the_live_cookie_even_when_the_request_fails(): void
    {
        $config = new Repository(['session' => ['cookie' => 'storefront']]);
        $options = PanelSession::fromArray(['staff_cookie' => '__Host-office']);
        self::assertSame('office', $options->cookieFor(false));
        $middleware = new UsePanelSessionCookie($config, $options);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('request interrupted');
        try {
            $middleware->handle(Request::create('https://example.test/admin'), static function () use ($config): Response {
                self::assertSame('__Host-office', $config->get('session.cookie'));
                throw new RuntimeException('request interrupted');
            });
        } finally {
            self::assertSame('storefront', $config->get('session.cookie'));
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidNames(): iterable
    {
        yield 'blank' => [['staff_cookie' => '']];
        yield 'prefix without name' => [['staff_cookie' => '__Host-']];
        yield 'malformed' => [['staff_cookie' => 'admin;path']];
        yield 'public collision on HTTP' => [['cookie' => 'staff_sid']];
        yield 'customer collision' => [['customer_cookie' => 'customer', 'staff_cookie' => 'customer']];
    }

    /** @param array<string, mixed> $config */
    #[DataProvider('invalidNames')]
    public function test_the_staff_cookie_has_a_distinct_valid_name(array $config): void
    {
        $this->expectException(InvalidConfiguration::class);
        PanelSession::fromArray($config);
    }
}
