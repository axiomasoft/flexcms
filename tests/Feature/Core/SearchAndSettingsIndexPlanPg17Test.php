<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Foundation\Settings\CascadeSettingsStore;
use Flex\Search\Index\Data\IndexTarget;
use Flex\Search\Internal\Postgres\PostgresCandidateDriver;
use Flex\Search\Internal\Postgres\SearchTextExpression;
use Flex\Search\Postgres\Contracts\PostgresCorpus;
use Flex\Search\Postgres\Data\PostgresCorpusRows;
use Flex\Search\Query\Data\Candidate;
use Flex\Search\Query\Data\CandidateRequest;
use Flex\Search\Query\Data\SearchSort;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestEnvironment;

final class SearchAndSettingsIndexPlanPg17Test extends TestCase
{
    private string $schema = '';

    private ?Connection $conn = null;

    private ?Dispatcher $events = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 'p09_idx_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $events = new Dispatcher($app);
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'pgsql');
        $capsule->getDatabaseManager()->setDefaultConnection('pgsql');
        $capsule->setEventDispatcher($events);
        $capsule->setAsGlobal();
        $app->instance('db', $capsule->getDatabaseManager());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $conn = $capsule->getConnection('pgsql');
        $conn->statement("CREATE SCHEMA \"{$this->schema}\"");
        $conn->statement("SET search_path TO \"{$this->schema}\"");

        $this->conn = $conn;
        $this->events = $events;
    }

    protected function tearDown(): void
    {
        if ($this->conn instanceof Connection) {
            $this->conn->statement('SET search_path TO public');
            if ($this->schema !== '') {
                $this->conn->statement("DROP SCHEMA IF EXISTS \"{$this->schema}\" CASCADE");
            }
            $this->conn->disconnect();
        }
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        parent::tearDown();
    }

    public function test_search_gin_and_nulls_last_btree_indexes_are_used_by_pg17_planner(): void
    {
        $conn = $this->conn;
        self::assertInstanceOf(Connection::class, $conn);

        $conn->statement(<<<'SQL'
            CREATE TABLE srch_articles (
                id    text PRIMARY KEY,
                title text NOT NULL,
                body  text NOT NULL,
                score integer NULL
            )
            SQL);

        $vectorSql = SearchTextExpression::vectorSql(['title', 'body'], 'simple', $conn->getQueryGrammar());
        $conn->statement("CREATE INDEX srch_articles_gin_ix ON srch_articles USING gin ({$vectorSql})");
        $conn->statement('CREATE INDEX srch_articles_score_ix ON srch_articles (score DESC NULLS LAST, id ASC)');

        $conn->statement(<<<'SQL'
            INSERT INTO srch_articles (id, title, body, score)
            SELECT
                'art-' || lpad(g::text, 5, '0'),
                CASE WHEN g IN (12, 777, 1500) THEN 'quasarflux guide ' || g ELSE 'standard article title ' || g END,
                'body content words lorem ipsum dolor sit amet item ' || g,
                CASE WHEN g % 10 = 0 THEN NULL ELSE g END
            FROM generate_series(1, 2500) AS g
            SQL);
        $conn->statement('ANALYZE srch_articles');

        $scope = $this->makeScope('01950000-0000-7000-8000-000000000010', '01950000-0000-7000-8000-0000000000a1');
        $entity = new EntityHandle('article');
        $corpus = new class implements PostgresCorpus
        {
            public function rows(IndexTarget $target, ConnectionInterface $connection): PostgresCorpusRows
            {
                return new PostgresCorpusRows(
                    query: $connection->table('srch_articles'),
                    idColumn: 'id',
                    searchColumns: ['title' => 'title', 'body' => 'body'],
                    sortColumns: ['score' => 'score'],
                );
            }
        };
        $driver = new PostgresCandidateDriver(
            connection: $conn,
            current: $this->makeCurrent($scope->accountId),
            corpus: $corpus,
        );
        $target = $driver->target($scope, $entity, str_repeat('b', 64));

        // 1. GIN text search plan.
        $captured = [];
        $stop = $this->captureQueries($captured);
        $textPage = $driver->candidates(new CandidateRequest(
            scope: $scope,
            generation: $target,
            text: 'quasarflux',
            searchFields: ['title', 'body'],
            filters: [],
            sort: [],
            recordIds: null,
            position: null,
            limit: 10,
        ));
        $stop();

        self::assertCount(3, $textPage->candidates);
        self::assertNotEmpty($captured);
        $textPlan = $this->explainPlan($conn, $captured[0]['sql'], $captured[0]['bindings']);
        self::assertStringContainsString('srch_articles_gin_ix', $textPlan);
        self::assertStringNotContainsString('"Node Type": "Seq Scan"', $textPlan);

        // 2. NULLS LAST B-tree sort plan + seamless pagination.
        $captured = [];
        $stop = $this->captureQueries($captured);
        $page1 = $driver->candidates(new CandidateRequest(
            scope: $scope,
            generation: $target,
            text: null,
            searchFields: [],
            filters: [],
            sort: [new SearchSort(field: 'score', descending: true)],
            recordIds: null,
            position: null,
            limit: 5,
        ));
        $stop();

        self::assertCount(5, $page1->candidates);
        self::assertNotNull($page1->nextPosition);
        self::assertSame('art-02499', $page1->candidates[0]->record->id);
        $sortPlan = $this->explainPlan($conn, $captured[0]['sql'], $captured[0]['bindings']);
        self::assertStringContainsString('srch_articles_score_ix', $sortPlan);
        self::assertStringNotContainsString('"Node Type": "Seq Scan"', $sortPlan);
        self::assertStringNotContainsString('"Node Type": "Sort"', $sortPlan);

        $page2 = $driver->candidates(new CandidateRequest(
            scope: $scope,
            generation: $target,
            text: null,
            searchFields: [],
            filters: [],
            sort: [new SearchSort(field: 'score', descending: true)],
            recordIds: null,
            position: $page1->nextPosition,
            limit: 5,
        ));
        self::assertCount(5, $page2->candidates);
        self::assertSame('art-02494', $page2->candidates[0]->record->id);
        self::assertSame([], array_intersect(
            array_map(static fn (Candidate $c): string => $c->record->id, $page1->candidates),
            array_map(static fn (Candidate $c): string => $c->record->id, $page2->candidates),
        ));
    }

    public function test_sys_settings_autoload_and_get_use_lookup_indexes(): void
    {
        $conn = $this->conn;
        self::assertInstanceOf(Connection::class, $conn);

        $dir = dirname(__DIR__, 3).'/core/foundation/database/migrations/tenant';
        foreach ([
            '2026_10_01_010040_create_sys_settings.php',
            '2026_12_30_010045_harden_sys_settings.php',
            '2026_12_31_010050_add_sys_settings_lookup_indexes.php',
        ] as $file) {
            $migration = require $dir.'/'.$file;
            if (is_object($migration) && method_exists($migration, 'up')) {
                $migration->up();
            }
        }

        // Seed 5,000 rows across 50 tenants + global + sites.
        $conn->statement(<<<'SQL'
            INSERT INTO sys_settings (
                id, tenant_id, scope_type, scope_id, scope_key, namespace, setting_key,
                value_json, is_secret, public_safe, autoload, schema_version, version, updated_at
            )
            SELECT
                ('01950000-0000-7000-8000-' || lpad(to_hex(g), 12, '0'))::uuid,
                ('01950000-0000-7000-9000-' || lpad(to_hex((g % 50) + 1), 12, '0'))::uuid,
                'tenant',
                NULL,
                NULL,
                'ns_' || (((g - 1) / 50) % 10),
                'key_' || ((g - 1) / 500),
                to_jsonb('val_' || g),
                false,
                true,
                (g % 2 = 0),
                1,
                1,
                clock_timestamp()
            FROM generate_series(1, 5000) AS g
            SQL);
        $conn->statement(<<<'SQL'
            INSERT INTO sys_settings (
                id, tenant_id, scope_type, scope_id, scope_key, namespace, setting_key,
                value_json, is_secret, public_safe, autoload, schema_version, version, updated_at
            ) VALUES (
                '01950000-0000-7000-8000-0000000f0001'::uuid,
                NULL, 'global', NULL, NULL, 'ns_1', 'key_1',
                '"global_val"', false, true, true, 1, 1, clock_timestamp()
            )
            SQL);
        $conn->statement('ANALYZE sys_settings');

        $store = new CascadeSettingsStore($conn);
        $tenantId = '01950000-0000-7000-9000-000000000001';

        $captured = [];
        $stop = $this->captureQueries($captured);
        $autoload = $store->autoload(tenantId: $tenantId);
        $stop();

        self::assertNotEmpty($autoload);
        $autoloadPlan = $this->explainPlan($conn, $captured[0]['sql'], $captured[0]['bindings']);
        self::assertStringContainsString('sys_settings_scope_ix', $autoloadPlan);
        self::assertStringNotContainsString('"Node Type": "Seq Scan"', $autoloadPlan);

        $captured = [];
        $stop = $this->captureQueries($captured);
        $value = $store->get('ns_1', 'key_1', $tenantId);
        $stop();

        self::assertNotNull($value);
        $getPlan = $this->explainPlan($conn, $captured[0]['sql'], $captured[0]['bindings']);
        self::assertMatchesRegularExpression('/sys_settings_(key_lookup_ix|scope_ix)/', $getPlan);
        self::assertStringNotContainsString('"Node Type": "Seq Scan"', $getPlan);
    }

    /**
     * @param  list<array{sql: string, bindings: array<mixed>}>  $captured
     * @return callable(): void
     */
    private function captureQueries(array &$captured): callable
    {
        $events = $this->events;
        self::assertInstanceOf(Dispatcher::class, $events);
        $events->listen(QueryExecuted::class, static function (QueryExecuted $event) use (&$captured): void {
            if (str_starts_with(ltrim(strtoupper($event->sql)), 'SELECT')) {
                $captured[] = ['sql' => $event->sql, 'bindings' => $event->bindings];
            }
        });

        return static function () use ($events): void {
            $events->forget(QueryExecuted::class);
        };
    }

    /** @param array<mixed> $bindings */
    private function explainPlan(Connection $conn, string $sql, array $bindings): string
    {
        $rows = $conn->select('EXPLAIN (FORMAT JSON) '.$sql, $bindings);
        self::assertNotEmpty($rows);
        $first = (array) $rows[0];
        $json = reset($first);
        self::assertIsString($json);

        return $json;
    }

    private function makeScope(string $accountId, string $workspaceId): DataScope
    {
        return new DataScope(
            deploymentId: 'default',
            accountId: $accountId,
            workspaceId: $workspaceId,
            bindingId: 'default',
            bindingGeneration: 1,
            accountIncarnation: 'default',
            restoreEpoch: str_repeat('a', 64),
            principalKind: 'user',
            principalId: 'usr-1',
        );
    }

    private function makeCurrent(string $accountId): CurrentWorkScope
    {
        $tenant = new TenantContext(new AccountRef($accountId, 'default', 'active', [], []), boxed: true);

        return new class($tenant) implements CurrentWorkScope
        {
            public function __construct(private readonly TenantContext $tenant) {}

            public function assert(DataScope $scope, ?ConnectionInterface $connection = null): TenantContext
            {
                return $this->tenant;
            }
        };
    }
}
