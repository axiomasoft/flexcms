<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use Closure;
use Flex\Schema\Analysis\MigrationTableNames;
use Flex\Schema\Data\SchemaPlan;
use Flex\Schema\Data\SchemaPolicy;
use Flex\Schema\Exceptions\SchemaPlanException;
use Flex\Schema\Execution\ApplySchema;
use Flex\Schema\Execution\CompareSchema;
use Flex\Schema\Execution\PlanSchema;
use Flex\Schema\Execution\SchemaLockGuard;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Events\Dispatcher;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;
use PHPUnit\Framework\TestCase;

final class SchemaHardeningTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/flexcms_sch_'.bin2hex(random_bytes(5));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $entry) {
            if ($entry instanceof \SplFileInfo) {
                $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
            }
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function test_plan_schema_includes_dedicated_module_and_uses_canonical_scope_order(): void
    {
        $specs = [
            ['pkg' => 'flexcms/tmod', 'name' => 'tenant', 'scope' => SchemaScope::Tenant, 'lifecycle' => SchemaLifecycle::Module, 'conn' => null],
            ['pkg' => 'axiomasoft/packman-modules', 'name' => 'tenant', 'scope' => SchemaScope::Tenant, 'lifecycle' => SchemaLifecycle::Platform, 'conn' => null],
            ['pkg' => 'flexcms/cmod', 'name' => 'central', 'scope' => SchemaScope::Central, 'lifecycle' => SchemaLifecycle::Module, 'conn' => null],
            ['pkg' => 'axiomasoft/packman-modules', 'name' => 'central', 'scope' => SchemaScope::Central, 'lifecycle' => SchemaLifecycle::Platform, 'conn' => null],
            ['pkg' => 'flexcms/dmod', 'name' => 'dedicated', 'scope' => SchemaScope::Dedicated, 'lifecycle' => SchemaLifecycle::Module, 'conn' => 'pgsql'],
            ['pkg' => 'flexcms/dplat', 'name' => 'dedicated', 'scope' => SchemaScope::Dedicated, 'lifecycle' => SchemaLifecycle::Platform, 'conn' => 'pgsql'],
        ];

        $items = [];
        $allowed = [];
        foreach ($specs as $spec) {
            $sub = $this->dir.'/'.str_replace('/', '_', $spec['pkg']).'_'.$spec['name'];
            mkdir($sub, 0700, true);
            $set = new SchemaSet(
                package: $spec['pkg'],
                name: $spec['name'],
                scope: $spec['scope'],
                path: $sub,
                version: 1,
                lifecycle: $spec['lifecycle'],
                connection: $spec['conn'],
            );
            $items[] = $set;
            $allowed[] = $set->id();
        }

        $sets = new class($items) implements SchemaSets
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
                    static fn (SchemaSet $set): bool => $set->scope === $scope && ($includeModules || $set->lifecycle === SchemaLifecycle::Platform),
                ));
            }

            public function get(string $id): SchemaSet
            {
                return $this->map[$id] ?? throw new \RuntimeException("Missing {$id}");
            }

            public function moduleSet(string $package): ?SchemaSet
            {
                return null;
            }
        };

        $migrator = self::createStub(Migrator::class);
        $migrator->method('paths')->willReturn([]);

        $host = new ConfigRepository(['packman' => ['schema' => ['auto_load_migrations' => false]]]);
        $planner = new PlanSchema(
            sets: $sets,
            config: $host,
            migrator: $migrator,
            policy: new SchemaPolicy(
                releaseId: 'rel-1',
                profile: 'cms',
                expectedDatabase: 'test_app',
                allowedSetIds: $allowed,
            ),
            tables: new MigrationTableNames($host),
            moduleBoundaryAvailable: true,
        );

        // Explicitly selecting either module must pull only its scope's journal.
        self::assertSame(['central', 'central'], array_column($planner->handle(['flexcms/cmod:central'], 'pgsql')->groups, 'scope'));
        self::assertSame(['tenant', 'tenant'], array_column($planner->handle(['flexcms/tmod:tenant'], 'pgsql')->groups, 'scope'));
        $plan = $planner->handle(['flexcms/tmod:tenant', 'flexcms/cmod:central', 'flexcms/dmod:dedicated', 'flexcms/dplat:dedicated'], 'pgsql');
        $order = array_map(static fn (array $g): string => $g['scope'].':'.$g['lifecycle'], $plan->groups);

        self::assertSame(PlanSchema::CANONICAL_BUCKET_ORDER, $order);
    }

    public function test_apply_schema_rejects_out_of_order_groups(): void
    {
        $db = self::createStub(DatabaseManager::class);
        $migrator = self::createStub(SchemaMigrator::class);
        $apply = new ApplySchema($db, $migrator, new CompareSchema($db, $migrator));

        $plan = new SchemaPlan(
            releaseId: 'rel-1',
            profile: 'cms',
            connection: 'pgsql',
            database: 'test_app',
            schemaName: 'public',
            groups: [
                ['scope' => 'tenant', 'lifecycle' => 'module', 'connection' => 'pgsql', 'setIds' => ['a:t'], 'batches' => [['a:t']]],
                ['scope' => 'central', 'lifecycle' => 'platform', 'connection' => 'pgsql', 'setIds' => ['b:c'], 'batches' => [['b:c']]],
            ],
            migrations: [],
            prefixOwners: [],
            tableOwners: [],
            compatibilityIssues: [],
            planDigest: str_repeat('a', 64),
        );

        try {
            $apply->handle($plan);
            self::fail('Expected SchemaPlanException for out-of-order groups.');
        } catch (SchemaPlanException $e) {
            self::assertSame('invalid_group_order', $e->errorCode);
        }
    }

    public function test_schema_lock_guard_detach_preserves_string_and_non_static_array_listeners(): void
    {
        $events = new Dispatcher;
        $target = new class
        {
            public function handle(mixed $event): void {}
        };
        $stringListener = 'App\\Listeners\\AuditListener@handle';
        $arrayListener = $target->handle(...);
        $nonStaticListener = [$target::class, 'handle'];
        $otherClosure = static function (mixed $event): void {};

        $ownedConn = static function (ConnectionEstablished $e): void {};
        $ownedQuery = static function (QueryExecuted $e): void {};
        $ownedStart = static function (MigrationStarted $e): void {};
        $ownedEnd = static function (MigrationEnded $e): void {};

        $seed = Closure::bind(function (string $eventName, string $listener): void {
            $existing = $this->listeners[$eventName] ?? [];
            if (! is_array($existing)) {
                $existing = [];
            }
            $existing[] = $listener;
            $this->listeners[$eventName] = $existing;
        }, $events, Dispatcher::class);
        self::assertNotNull($seed);
        $seed(QueryExecuted::class, $stringListener);
        $events->listen(QueryExecuted::class, $arrayListener);
        $events->listen(QueryExecuted::class, $nonStaticListener);
        $events->listen(QueryExecuted::class, $otherClosure);

        $guard = new SchemaLockGuard(self::createStub(DatabaseManager::class));
        $guard->attachListeners($events, $ownedConn, $ownedQuery, $ownedStart, $ownedEnd);
        $guard->detachListeners($events, $ownedConn, $ownedQuery, $ownedStart, $ownedEnd);

        $remaining = $events->getRawListeners()[QueryExecuted::class] ?? [];
        self::assertIsArray($remaining);
        self::assertCount(4, $remaining);
        self::assertSame($stringListener, $remaining[0]);
        self::assertSame($arrayListener, $remaining[1]);
        self::assertSame($nonStaticListener, $remaining[2]);
        self::assertSame($otherClosure, $remaining[3]);
    }
}
