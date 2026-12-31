<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use Flex\Schema\Execution\TenantModuleSchemaSets;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;
use Packman\Schema\Exceptions\SchemaSetException;
use PHPUnit\Framework\TestCase;

final class TenantModuleSchemaSetsTest extends TestCase
{
    public function test_only_central_module_sets_move_to_the_tenant_scope(): void
    {
        $sets = new TenantModuleSchemaSets($this->declared(
            new SchemaSet('acme/platform', 'main', SchemaScope::Central, __DIR__, 1),
            new SchemaSet('acme/addon', 'main', SchemaScope::Central, __DIR__, 2, ['pgsql', 'sqlite'], SchemaLifecycle::Module, ['acme/platform'], null, ['acme/other:main']),
            new SchemaSet('acme/apart', 'main', SchemaScope::Dedicated, __DIR__, 1, lifecycle: SchemaLifecycle::Module, connection: 'control'),
        ));

        self::assertSame(['acme/platform:main'], $this->ids($sets->forScope(SchemaScope::Central, true)));
        self::assertSame(['acme/apart:main'], $this->ids($sets->forScope(SchemaScope::Dedicated, true)));
        self::assertSame([], $sets->forScope(SchemaScope::Tenant, false));
        self::assertEquals(
            new SchemaSet('acme/addon', 'main', SchemaScope::Tenant, __DIR__, 2, ['pgsql', 'sqlite'], SchemaLifecycle::Module, ['acme/platform'], null, ['acme/other:main']),
            $sets->moduleSet('acme/addon'),
        );
        self::assertNull($sets->moduleSet('acme/apart'));
    }

    public function test_a_moved_set_must_not_reuse_a_tenant_migration_name(): void
    {
        $path = dirname(__DIR__, 3).'/packages/site/database/migrations';
        $this->expectException(SchemaSetException::class);

        new TenantModuleSchemaSets($this->declared(
            new SchemaSet('acme/tenant', 'main', SchemaScope::Tenant, $path, 1),
            new SchemaSet('acme/addon', 'main', SchemaScope::Central, $path, 1, lifecycle: SchemaLifecycle::Module),
        ));
    }

    private function declared(SchemaSet ...$sets): SchemaSets
    {
        $declared = self::createStub(SchemaSets::class);
        $declared->method('all')->willReturn(array_values($sets));

        return $declared;
    }

    /**
     * @param  list<SchemaSet>  $sets
     * @return list<string>
     */
    private function ids(array $sets): array
    {
        return array_map(static fn (SchemaSet $set): string => $set->id(), $sets);
    }
}
