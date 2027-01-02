<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel\Support;

use Flex\Kernel\Support\Slug;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SlugAndUuidTest extends TestCase
{
    public function test_slug_validation_and_wire_prefix_collision_detection(): void
    {
        self::assertTrue(Slug::isValid('sales-hub'));
        self::assertFalse(Slug::isValid('Sales_Hub'));
        self::assertTrue(Slug::isValid('cms-app', Slug::APP_WIRE_PATTERN));
        self::assertFalse(Slug::isValid('cms-', Slug::APP_WIRE_PATTERN));
        self::assertSame('sales_hub', Slug::toWirePrefix('sales-hub'));
        self::assertSame('blog', Slug::assertValid('blog', 'site slug'));

        Slug::assertNoWirePrefixCollision(['cms', 'sales-hub', 'billing']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('collision');
        Slug::assertNoWirePrefixCollision(['sales-hub', 'sales_hub']);
    }
}
