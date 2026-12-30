<?php

declare(strict_types=1);

namespace Tests\Feature\Schema;

use FlexCMS\Schema\Execution\CompareSchema;
use FlexCMS\Schema\Execution\SchemaGroupExecutor;
use FlexCMS\Schema\Execution\SchemaLockGuard;
use Illuminate\Database\DatabaseManager;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaScope;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SchemaGroupExecutorTest extends TestCase
{
    public function test_mixed_central_and_tenant_sets_execute_in_separate_migrate_sets_calls(): void
    {
        $controlSet = new SchemaSet(
            package: 'flexcms/delivery',
            name: 'control',
            scope: SchemaScope::Dedicated,
            path: '/tmp/control',
            version: 1,
            connection: 'control',
        );
        $centralSet = new SchemaSet(
            package: 'axiomasoft/azguard',
            name: 'central',
            scope: SchemaScope::Central,
            path: '/tmp/azguard',
            version: 1,
        );
        $tenantSet = new SchemaSet(
            package: 'axiomasoft/packman-modules',
            name: 'tenant',
            scope: SchemaScope::Tenant,
            path: '/tmp/packman',
            version: 1,
        );

        $sets = $this->makeSets([$tenantSet, $centralSet, $controlSet]);
        /** @var list<array{ids: list<string>, connection: ?string}> $calls */
        $calls = [];

        $migrator = $this->makeRecordingMigrator($sets, $calls);
        $db = self::createStub(DatabaseManager::class);
        $executor = new SchemaGroupExecutor(
            db: $db,
            migrator: $migrator,
            compare: new CompareSchema($db, $migrator),
            lockGuard: new SchemaLockGuard($db),
        );

        $applied = $executor->executeSetsByScope(
            $sets,
            ['axiomasoft/packman-modules:tenant', 'axiomasoft/azguard:central'],
            defaultConnection: 'pgsql',
        );

        self::assertCount(2, $calls);
        self::assertSame(['ids' => ['axiomasoft/azguard:central'], 'connection' => 'pgsql'], $calls[0]);
        self::assertSame(['ids' => ['axiomasoft/packman-modules:tenant'], 'connection' => 'pgsql'], $calls[1]);
        self::assertSame(['mig:axiomasoft/azguard:central', 'mig:axiomasoft/packman-modules:tenant'], $applied);

        /** @var list<array{ids: list<string>, connection: ?string}> $calls */
        $calls = [];
        $appliedAll = $executor->executeSetsByScope(
            $sets,
            ['axiomasoft/packman-modules:tenant', 'axiomasoft/azguard:central', 'flexcms/delivery:control'],
            defaultConnection: 'pgsql',
        );

        self::assertCount(3, $calls);
        self::assertSame(['ids' => ['flexcms/delivery:control'], 'connection' => null], $calls[0]);
        self::assertSame(['ids' => ['axiomasoft/azguard:central'], 'connection' => 'pgsql'], $calls[1]);
        self::assertSame(['ids' => ['axiomasoft/packman-modules:tenant'], 'connection' => 'pgsql'], $calls[2]);
        self::assertSame([
            'mig:flexcms/delivery:control',
            'mig:axiomasoft/azguard:central',
            'mig:axiomasoft/packman-modules:tenant',
        ], $appliedAll);
    }

    public function test_failure_in_earlier_scope_prevents_running_later_scope(): void
    {
        $centralSet = new SchemaSet(
            package: 'axiomasoft/azguard',
            name: 'central',
            scope: SchemaScope::Central,
            path: '/tmp/azguard',
            version: 1,
        );
        $tenantSet = new SchemaSet(
            package: 'axiomasoft/packman-modules',
            name: 'tenant',
            scope: SchemaScope::Tenant,
            path: '/tmp/packman',
            version: 1,
        );
        $sets = $this->makeSets([$centralSet, $tenantSet]);
        /** @var list<array{ids: list<string>, connection: ?string}> $calls */
        $calls = [];

        $migrator = new class($calls) implements SchemaMigrator
        {
            /** @param list<array{ids: list<string>, connection: ?string}> $calls */
            public function __construct(
                private array &$calls,
            ) {}

            public function migrate(SchemaScope $scope, ?string $connection = null, bool $includeModules = false): array
            {
                return [];
            }

            public function migrateSets(array $ids, ?string $connection = null): array
            {
                $this->calls[] = ['ids' => $ids, 'connection' => $connection];
                if (in_array('axiomasoft/azguard:central', $ids, true)) {
                    throw new RuntimeException('central scope failed');
                }

                return [];
            }

            public function status(SchemaScope $scope, ?string $connection = null): array
            {
                return [];
            }
        };

        $db = self::createStub(DatabaseManager::class);
        $executor = new SchemaGroupExecutor(
            db: $db,
            migrator: $migrator,
            compare: new CompareSchema($db, $migrator),
            lockGuard: new SchemaLockGuard($db),
        );

        try {
            $executor->executeSetsByScope($sets, ['axiomasoft/packman-modules:tenant', 'axiomasoft/azguard:central'], 'pgsql');
            self::fail('Expected RuntimeException from central scope.');
        } catch (RuntimeException $e) {
            self::assertSame('central scope failed', $e->getMessage());
        }

        self::assertCount(1, $calls);
        self::assertSame(['axiomasoft/azguard:central'], $calls[0]['ids']);
    }

    /** @param list<SchemaSet> $items */
    private function makeSets(array $items): SchemaSets
    {
        return new class($items) implements SchemaSets
        {
            /** @var array<string, SchemaSet> */
            private array $map = [];

            /** @param list<SchemaSet> $items */
            public function __construct(array $items)
            {
                foreach ($items as $item) {
                    $this->map[$item->id()] = $item;
                }
            }

            public function all(): array
            {
                return array_values($this->map);
            }

            public function forScope(SchemaScope $scope, bool $includeModules = true): array
            {
                return array_values(array_filter(
                    $this->map,
                    static fn (SchemaSet $set): bool => $set->scope === $scope,
                ));
            }

            public function get(string $id): SchemaSet
            {
                return $this->map[$id] ?? throw new RuntimeException("Unknown set {$id}");
            }

            public function moduleSet(string $package): ?SchemaSet
            {
                foreach ($this->map as $set) {
                    if ($set->package === $package) {
                        return $set;
                    }
                }

                return null;
            }
        };
    }

    /** @param list<array{ids: list<string>, connection: ?string}> $calls */
    private function makeRecordingMigrator(SchemaSets $sets, array &$calls): SchemaMigrator
    {
        return new class($sets, $calls) implements SchemaMigrator
        {
            /** @param list<array{ids: list<string>, connection: ?string}> $calls */
            public function __construct(
                private readonly SchemaSets $sets,
                private array &$calls,
            ) {}

            public function migrate(SchemaScope $scope, ?string $connection = null, bool $includeModules = false): array
            {
                return [];
            }

            public function migrateSets(array $ids, ?string $connection = null): array
            {
                $scopes = array_unique(array_map(
                    fn (string $id): string => $this->sets->get($id)->scope->value,
                    $ids,
                ));
                if (count($scopes) > 1) {
                    throw new \InvalidArgumentException('Explicit schema sets must belong to one scope.');
                }
                $this->calls[] = ['ids' => $ids, 'connection' => $connection];

                return array_map(static fn (string $id): string => 'mig:'.$id, $ids);
            }

            public function status(SchemaScope $scope, ?string $connection = null): array
            {
                return [];
            }
        };
    }
}
