<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel\Support;

use Flex\Kernel\Support\Slug;
use Flex\Kernel\Support\Uuid;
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

    public function test_uuid_and_uuid_v7_validation(): void
    {
        $v4 = '550e8400-e29b-41d4-a716-446655440000';
        $v7 = '01950000-000a-7000-800b-00000000000f';

        self::assertTrue(Uuid::isValid($v4));
        self::assertFalse(Uuid::isValidV7($v4));
        self::assertTrue(Uuid::isValid($v7));
        self::assertTrue(Uuid::isValidV7($v7));
        self::assertFalse(Uuid::isValidV7(strtoupper($v7)));
        self::assertSame($v7, Uuid::assertValidV7($v7));

        $this->expectException(InvalidArgumentException::class);
        Uuid::assertValidV7($v4, 'tenantId');
    }
}
