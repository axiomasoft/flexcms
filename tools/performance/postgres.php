<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Symfony\Component\HttpFoundation\Response;

/** A single diagnostic GET through the private QA FastCGI entry, after the timing series. */
final class PostgresProbe
{
    private const array TABLES = ['site_bindings', 'site_sites', 'pub_release_heads', 'pub_releases'];

    /** @var list<QueryExecuted> */
    private array $reads = [];

    private bool $capturing = true;

    public function __construct(
        private readonly string $schema,
        private readonly string $installation,
        private readonly string $sha,
    ) {
        if (preg_match('/\Aassembled_probe_[0-9a-f]{16}\z/', $schema) !== 1
            || preg_match('/\A[0-9a-f]{40}\z/', $sha) !== 1) {
            throw new InvalidArgumentException('Expected an isolated HTTP fixture and a full Git SHA.');
        }
    }

    public function capture(QueryExecuted $event): void
    {
        if ($this->capturing) {
            $this->reads[] = $event;
        }
    }

    /** @return array<string, mixed> */
    public function report(Response $response): array
    {
        $this->capturing = false;
        $html = $response->getContent();
        if (! $response->isOk() || ! is_string($html) || ! str_contains($html, 'Добро пожаловать в FlexCMS')) {
            throw new RuntimeException('Unexpected fixture response.');
        }

        if (count($this->reads) !== 2) {
            throw new RuntimeException('Expected exactly two queries on a warm GET.');
        }
        [$binding, $head] = $this->reads;
        $db = $binding->connection;
        if ($db !== $head->connection || $db->transactionLevel() !== 0
            || preg_match('/^\s*SELECT\b.*\bFROM\s+site_bindings\b.*\bJOIN\s+site_sites\b/is', $binding->sql) !== 1
            || preg_match('/^\s*SELECT\b.*\bFROM\s+pub_release_heads\b.*\bJOIN\s+pub_releases\b/is', $head->sql) !== 1
            || ($binding->bindings[0] ?? null) !== $this->installation
            || ($head->bindings[0] ?? null) !== $this->installation) {
            throw new RuntimeException('Unexpected connection, scope or statement on the guest path.');
        }

        return $db->transaction(function () use ($db, $binding, $head, $html): array {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            if ($db->scalar('SELECT current_schema()') !== $this->schema
                || $db->scalar("SELECT current_setting('server_version_num')::integer / 10000") !== 17) {
                throw new RuntimeException('Expected the active PostgreSQL 17 HTTP fixture.');
            }

            // Explain both reads before any scans for fixture counts or result verification.
            $plans = ['binding' => self::explain($binding), 'head' => self::explain($head)];
            $site = $db->selectOne($binding->sql, $binding->bindings);
            $release = $db->selectOne($head->sql, $head->bindings);
            if (($site->host ?? null) !== 'main.example.test'
                || ! is_string($site->site_id ?? null) || $site->site_id !== ($head->bindings[1] ?? null)
                || ($release->release_no ?? null) !== 1 || ! is_string($release->manifest_hash ?? null)
                || preg_match('/\A[0-9a-f]{64}\z/', $release->manifest_hash) !== 1) {
                throw new RuntimeException('The resolved site does not point to the published fixture release.');
            }

            $settings = [];
            /** @var list<object{name: string, value: string}> $rows */
            $rows = $db->select(<<<'SQL'
                SELECT name, current_setting(name) AS value FROM pg_settings
                 WHERE name IN ('server_version', 'block_size', 'shared_buffers', 'work_mem', 'effective_cache_size',
                                'random_page_cost', 'seq_page_cost', 'default_statistics_target', 'plan_cache_mode',
                                'track_io_timing', 'jit')
                 ORDER BY name
                SQL);
            foreach ($rows as $row) {
                $settings[$row->name] = $row->value;
            }

            return [
                'sha' => $this->sha,
                'digest' => hash('sha256', $html),
                'release_no' => $release->release_no,
                'settings' => $settings,
                'plans' => $plans,
                'tables' => self::tables($db),
                'correct' => true,
            ];
        });
    }

    /** @return array<array-key, mixed> */
    private static function explain(QueryExecuted $read): array
    {
        $json = $read->connection->scalar(
            'EXPLAIN (ANALYZE, BUFFERS, SETTINGS, FORMAT JSON) '.$read->sql,
            $read->bindings,
        );
        if (! is_string($json)) {
            throw new RuntimeException('Missing PostgreSQL JSON plan.');
        }
        $plan = json_decode($json, true, flags: JSON_THROW_ON_ERROR)[0] ?? null;
        if (! is_array($plan) || ($plan['Plan']['Actual Rows'] ?? null) !== 1
            || ($plan['Plan']['Actual Loops'] ?? null) !== 1
            || ! isset($plan['Plan']['Shared Hit Blocks'], $plan['Plan']['Shared Read Blocks'],
                $plan['Planning Time'], $plan['Execution Time'])) {
            throw new RuntimeException('Expected a complete single-row plan with buffer counts.');
        }

        return $plan;
    }

    /** @return array<string, array<string, mixed>> */
    private static function tables(Connection $db): array
    {
        $tables = [];
        foreach (self::TABLES as $table) {
            /** @var object{rows: int, table_bytes: int, indexes_bytes: int, total_bytes: int} $size */
            $size = $db->selectOne(<<<SQL
                SELECT count(*) AS rows, pg_table_size(?::regclass) AS table_bytes,
                       pg_indexes_size(?::regclass) AS indexes_bytes, pg_total_relation_size(?::regclass) AS total_bytes
                  FROM {$table}
                SQL, [$table, $table, $table]);
            $indexes = $db->select(<<<'SQL'
                SELECT indexname AS name, indexdef AS definition,
                       pg_relation_size(format('%I.%I', schemaname, indexname)::regclass) AS bytes
                  FROM pg_indexes
                 WHERE schemaname = current_schema() AND tablename = ?
                 ORDER BY indexname
                SQL, [$table]);
            if ($size->rows < 1 || $indexes === []) {
                throw new RuntimeException("Missing rows or indexes for {$table}.");
            }
            $tables[$table] = [
                'rows' => $size->rows,
                'table_bytes' => $size->table_bytes,
                'indexes_bytes' => $size->indexes_bytes,
                'total_bytes' => $size->total_bytes,
                'indexes' => $indexes,
            ];
        }

        return $tables;
    }
}
