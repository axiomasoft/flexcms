<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use Flex\Schema\Analysis\MigrationTableNames;
use Flex\Schema\Contracts\VendorMigrationResolver;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as Config;
use LogicException;
use PHPUnit\Framework\TestCase;

final class MigrationTableNamesTest extends TestCase
{
    public function test_vendor_resolvers_are_injected_from_the_owning_container_and_fail_closed(): void
    {
        $app = new Container;
        $app->instance(Config::class, new Repository([
            'packman' => ['schema' => ['table_prefix' => 'host_']],
        ]));
        $custom = self::createStub(VendorMigrationResolver::class);
        $custom->method('supports')->willReturnCallback(static fn (string $base): bool => $base === 'CustomMigration');
        $custom->method('resolveTableName')->willThrowException(new LogicException('invalid mapping'));
        $app->instance('custom.tables', $custom);
        $app->tag('custom.tables', VendorMigrationResolver::class);

        $tables = $app->make(MigrationTableNames::class);
        self::assertSame('host_roles', $tables->resolve('roles', 'PackmanMigration', false));
        self::assertSame('roles', $tables->resolve('roles', 'PackmanMigration', true));
        self::assertSame('v_files', $tables->resolve('v_files', 'VaulterMigration', false));
        self::assertSame('files', $tables->resolve('files', null, false));
        $this->expectExceptionMessage('invalid mapping');
        $tables->resolve('records', 'CustomMigration', false);
    }
}
