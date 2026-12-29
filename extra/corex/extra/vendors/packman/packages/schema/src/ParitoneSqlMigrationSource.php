<?php

declare(strict_types=1);

namespace Packman\Schema;

use Illuminate\Database\Connection;
use JsonException;
use Packman\Attributes\Api;
use Packman\Schema\Exceptions\InvalidSchemaException;
use PDO;
use Throwable;

/**
 * Reads and validates a `paritone-migrations.v1` manifest, verifying every SQL file's SHA-256 before migration.
 *
 * @phpstan-type ParitoneMetadata array{format: string, package_name: string, schema_namespace: string, dialect: string, owned_prefixes: non-empty-list<string>, owner_runtime: string, min_reader_version: string, min_writer_version: string, manifest_path: string, sql_directory: string}
 * @phpstan-type ParitoneStep array{version: int, file: string, path: string, sha256: string, rendered_sha256: string, sql: string, baseline: ?string, concurrently: bool}
 */
#[Api(since: '0.1.3')]
final readonly class ParitoneSqlMigrationSource
{
    public const string FORMAT = 'paritone-migrations.v1';

    public const string DIALECT_PG19 = 'pg19';

    public const int MIN_PG19_VERSION_NUM = 190000;

    private const int MAX_SAFE_VERSION = 9007199254740991;

    private const int MAX_SQL_BYTES = 16_777_216;

    /** @var list<string> */
    private const array REQUIRED_KEYS = ['format', 'package_name', 'schema_namespace', 'dialect', 'owned_prefixes', 'owner_runtime', 'min_reader_version', 'min_writer_version', 'migrations'];

    private const string HISTORY_DDL = "CREATE TABLE IF NOT EXISTS ax_schema_migrations (schema_namespace TEXT NOT NULL, package_name TEXT NOT NULL, dialect TEXT NOT NULL CHECK (dialect IN ('pg19', 'sqlite3mc')), version TEXT NOT NULL, sha256 TEXT NOT NULL, rendered_sha256 TEXT NOT NULL, owner_runtime TEXT NOT NULL CHECK (owner_runtime IN ('php', 'rust', 'shared_read')), min_reader_version TEXT NOT NULL, min_writer_version TEXT NOT NULL, adoption_source TEXT, applied_at TIMESTAMPTZ NOT NULL DEFAULT now(), PRIMARY KEY (schema_namespace, package_name, dialect, version))";

    /**
     * @param  ParitoneMetadata  $metadata
     * @param  non-empty-list<ParitoneStep>  $steps
     */
    private function __construct(private array $metadata, private array $steps) {}

    /** Loads from either a `manifest.json` file path or a migrations directory containing `manifest.json`. */
    public static function fromManifest(string $manifestPath, ?string $sqlDirectory = null): self
    {
        $resolved = is_dir($manifestPath) ? rtrim($manifestPath, '/\\').'/manifest.json' : $manifestPath;
        $raw = is_file($resolved) && is_readable($resolved) ? file_get_contents($resolved) : false;
        self::ensure(is_string($raw), "Paritone manifest not readable: {$resolved}.");

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw InvalidSchemaException::fromProblems(["Paritone manifest invalid JSON: {$e->getMessage()}."]);
        }

        self::ensure(is_array($decoded), 'Paritone manifest root must be a JSON object.');
        self::ensure(($missing = array_diff(self::REQUIRED_KEYS, array_keys($decoded))) === [], 'Paritone manifest missing required keys: '.implode(', ', $missing).'.');
        self::ensure(($unknown = array_diff(array_keys($decoded), self::REQUIRED_KEYS)) === [], 'Paritone manifest contains unknown keys: '.implode(', ', $unknown).'.');
        self::ensure($decoded['format'] === self::FORMAT, 'Paritone manifest format must be "paritone-migrations.v1".');
        self::ensure($decoded['dialect'] === self::DIALECT_PG19, 'Paritone manifest dialect must be "pg19" for PHP migrations.');
        self::ensure(is_string($decoded['owner_runtime']) && in_array($decoded['owner_runtime'], ['php', 'rust', 'shared_read'], true), 'Paritone manifest owner_runtime must be one of: php, rust, shared_read.');
        $namespace = self::matchString($decoded['schema_namespace'], '/\A[a-z][a-z0-9_]{0,62}\z/', 'schema_namespace');
        self::ensure(! str_starts_with($namespace, 'pg_') && $namespace !== 'information_schema', "Paritone manifest schema_namespace [{$namespace}] targets a reserved PostgreSQL system schema.");
        $sqlDir = rtrim($sqlDirectory ?? dirname($resolved).'/'.self::DIALECT_PG19, '/\\');
        self::ensure(is_dir($sqlDir) && ! is_link($sqlDir), "Paritone SQL directory does not exist: {$sqlDir}.");

        return new self([
            'format' => self::FORMAT, 'package_name' => self::matchString($decoded['package_name'], '/\A[a-z][a-z0-9_\/-]*\z/', 'package_name'),
            'schema_namespace' => $namespace, 'dialect' => self::DIALECT_PG19, 'owned_prefixes' => self::validatePrefixes($decoded['owned_prefixes']),
            'owner_runtime' => $decoded['owner_runtime'], 'min_reader_version' => self::matchString($decoded['min_reader_version'], '/\A.+\z/s', 'min_reader_version'),
            'min_writer_version' => self::matchString($decoded['min_writer_version'], '/\A.+\z/s', 'min_writer_version'), 'manifest_path' => $resolved, 'sql_directory' => $sqlDir,
        ], self::loadSteps($decoded['migrations'], $sqlDir, $namespace));
    }

    /** @return ParitoneMetadata */
    public function metadata(): array
    {
        return $this->metadata;
    }

    /** @return non-empty-list<ParitoneStep> */
    public function migrations(): array
    {
        foreach ($this->steps as $step) {
            self::readAndVerifySql($step['path'], $this->metadata['sql_directory'], $step['file'], $step['sha256']);
        }

        return $this->steps;
    }

    /** @return list<int> */
    public function apply(Connection|PDO $connection): array
    {
        $pdo = $connection instanceof Connection ? $connection->getPdo() : $connection;
        self::ensure($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql', 'Paritone SQL migrations require a PostgreSQL 19+ connection.');
        $versionNum = self::queryScalar($pdo, "SELECT pg_catalog.current_setting('server_version_num')::int");
        self::ensure(is_numeric($versionNum) && (int) $versionNum >= self::MIN_PG19_VERSION_NUM, sprintf('Paritone SQL migrations require PostgreSQL 19+ (server_version_num >= %d).', self::MIN_PG19_VERSION_NUM));

        $steps = $this->migrations();
        $originalSearchPath = self::queryScalar($pdo, "SELECT pg_catalog.current_setting('search_path')");
        self::ensure(is_string($originalSearchPath), 'Unable to read PostgreSQL session search_path.');

        $pdo->exec(self::HISTORY_DDL);
        $historyTable = self::queryScalar($pdo, "SELECT pg_catalog.format('%I.%I', n.nspname, c.relname) FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace WHERE c.oid = pg_catalog.to_regclass('ax_schema_migrations')");
        self::ensure(is_string($historyTable) && $historyTable !== '', 'Unable to resolve ax_schema_migrations table location.');

        $ns = $this->metadata['schema_namespace'];
        $pkg = $this->metadata['package_name'];
        $history = $pdo->prepare("SELECT version, sha256, rendered_sha256 FROM {$historyTable} WHERE schema_namespace = ? AND package_name = ? AND dialect = 'pg19' ORDER BY length(version), version");
        $history->execute([$ns, $pkg]);
        $seen = 0;

        foreach ($history->fetchAll(PDO::FETCH_NUM) as $row) {
            $step = $steps[$seen++] ?? null;
            self::ensure(
                $step !== null
                    && is_array($row)
                    && count($row) === 3
                    && is_string($row[0]) && $row[0] === (string) $step['version']
                    && is_string($row[1]) && hash_equals($step['sha256'], $row[1])
                    && is_string($row[2]) && hash_equals($step['rendered_sha256'], $row[2]),
                'RECONCILIATION_REQUIRED: Applied ax_schema_migrations history does not match manifest.',
            );
        }

        $record = $pdo->prepare("INSERT INTO {$historyTable} (schema_namespace, package_name, dialect, version, sha256, rendered_sha256, owner_runtime, min_reader_version, min_writer_version, adoption_source) VALUES (?, ?, 'pg19', ?, ?, ?, ?, ?, ?, ?)");
        $setMigrationPath = $pdo->prepare(
            self::searchPathIncludesPublic($originalSearchPath)
                ? "SELECT pg_catalog.set_config('search_path', pg_catalog.quote_ident(?) || ',public', ?)"
                : "SELECT pg_catalog.set_config('search_path', pg_catalog.quote_ident(?), ?)",
        );
        $restorePath = $pdo->prepare("SELECT pg_catalog.set_config('search_path', ?, ?)");
        $applied = [];

        foreach (array_slice($steps, $seen) as $step) {
            $tx = ! $step['concurrently'];
            $failed = false;

            if ($tx) {
                $pdo->beginTransaction();
            }

            try {
                if ($step['baseline'] !== null) {
                    $fpFunc = self::queryScalar($pdo, "SELECT pg_catalog.format('%I.%I', n.nspname, p.proname) FROM pg_catalog.pg_proc p JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace WHERE p.oid = pg_catalog.to_regprocedure('ax_schema_fingerprint(text, text[])')");
                    self::ensure(is_string($fpFunc) && $fpFunc !== '', 'Unable to resolve ax_schema_fingerprint(text, text[]) function location.');
                    $fpStmt = $pdo->prepare("SELECT {$fpFunc}(?, ?::text[])");
                    $fpStmt->execute([$ns, '{'.implode(',', $this->metadata['owned_prefixes']).'}']);
                    $fp = $fpStmt->fetchColumn();
                    self::ensure(is_string($fp) && hash_equals($step['baseline'], $fp), 'RECONCILIATION_REQUIRED: Live PG19 fingerprint does not match manifest baseline.');
                } else {
                    $setMigrationPath->execute([$ns, $tx ? 'true' : 'false']);
                    $pdo->exec($step['sql']);
                    $restorePath->execute([$originalSearchPath, $tx ? 'true' : 'false']);
                }

                $record->execute([$ns, $pkg, (string) $step['version'], $step['sha256'], $step['rendered_sha256'], $this->metadata['owner_runtime'], $this->metadata['min_reader_version'], $this->metadata['min_writer_version'], $step['baseline'] !== null ? 'baseline' : 'executed']);

                if ($tx) {
                    $pdo->commit();
                }
            } catch (Throwable $e) {
                $failed = true;

                if ($tx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                throw $e;
            } finally {
                if (! $pdo->inTransaction()) {
                    try {
                        $restorePath->execute([$originalSearchPath, 'false']);
                    } catch (Throwable $restoreError) {
                        if (! $failed) {
                            throw $restoreError;
                        }
                    }
                }
            }

            $applied[] = $step['version'];
        }

        return $applied;
    }

    private static function queryScalar(PDO $pdo, string $sql): mixed
    {
        $stmt = $pdo->query($sql);

        return $stmt !== false ? $stmt->fetchColumn() : false;
    }

    /** @return non-empty-list<string> */
    private static function validatePrefixes(mixed $raw): array
    {
        self::ensure(is_array($raw) && $raw !== [] && array_is_list($raw), 'Paritone manifest owned_prefixes must be a non-empty list.');
        $checked = [];

        foreach ($raw as $prefix) {
            self::ensure(is_string($prefix) && preg_match('/\A(?!(?:pg|ax|sql)_)[a-z][a-z0-9_]*_\z/', $prefix) === 1, 'Paritone manifest contains an invalid or reserved owned_prefix.');

            foreach ($checked as $existing) {
                self::ensure(! str_starts_with($prefix, $existing) && ! str_starts_with($existing, $prefix), "Paritone manifest owned_prefixes collide: {$existing} and {$prefix}.");
            }

            $checked[] = $prefix;
        }

        return $checked;
    }

    /** @return non-empty-list<ParitoneStep> */
    private static function loadSteps(mixed $rawMigrations, string $sqlDir, string $namespace): array
    {
        self::ensure(is_array($rawMigrations) && $rawMigrations !== [] && array_is_list($rawMigrations), 'Paritone manifest migrations must be a non-empty list.');
        $steps = [];
        $previous = 0;

        foreach ($rawMigrations as $entry) {
            self::ensure(is_array($entry) && array_diff(array_keys($entry), ['version', 'file', 'sha256', 'baseline', 'concurrently']) === [], 'Paritone manifest migration entry has invalid structure or unknown keys.');
            self::ensure(is_int($version = $entry['version'] ?? null) && $version > $previous && $version <= self::MAX_SAFE_VERSION, 'Paritone manifest migration versions must be strictly increasing positive integers.');
            $previous = $version;
            $file = self::matchString($entry['file'] ?? null, '/\A[a-zA-Z0-9_-]+\.sql\z/', 'migrations[].file');
            $sha256 = self::matchString($entry['sha256'] ?? null, '/\A[a-f0-9]{64}\z/', 'migrations[].sha256');
            $hasBaseline = array_key_exists('baseline', $entry);
            $hasConcurrently = array_key_exists('concurrently', $entry);
            self::ensure(! $hasBaseline || ! $hasConcurrently, "Paritone migration {$file} cannot declare both baseline and concurrently.");
            $baseline = $hasBaseline ? self::matchString($entry['baseline'], '/\A[a-f0-9]{64}\z/', 'migrations[].baseline') : null;
            self::ensure(is_bool($concurrently = $hasConcurrently ? $entry['concurrently'] : false), "Paritone migration {$file} concurrently flag must be boolean.");
            $rendered = str_replace('__SCHEMA__', $namespace, self::readAndVerifySql($path = $sqlDir.'/'.$file, $sqlDir, $file, $sha256));
            self::ensure(! $concurrently || preg_match('/\ACREATE\s+(?:UNIQUE\s+)?INDEX\s+CONCURRENTLY\s+[^;]+;?\z/is', trim($rendered)) === 1, "Paritone migration {$file} with concurrently=true must contain a single CREATE INDEX CONCURRENTLY statement.");
            $steps[] = ['version' => $version, 'file' => $file, 'path' => $path, 'sha256' => $sha256, 'rendered_sha256' => hash('sha256', $rendered), 'sql' => $rendered, 'baseline' => $baseline, 'concurrently' => $concurrently];
        }

        return $steps;
    }

    private static function readAndVerifySql(string $path, string $sqlDir, string $file, string $expected): string
    {
        self::ensure(! is_link($path), "Paritone SQL migration file must not be a symlink: {$file}.");
        $realDir = realpath($sqlDir);
        $realPath = realpath($path);
        self::ensure(
            is_string($realDir) && is_string($realPath) && str_starts_with($realPath, $realDir.DIRECTORY_SEPARATOR),
            "Paritone SQL migration file escapes SQL directory: {$file}.",
        );
        self::ensure(is_file($realPath) && is_readable($realPath), "Paritone SQL migration file not readable: {$file}.");
        $size = filesize($realPath);
        self::ensure(is_int($size) && $size <= self::MAX_SQL_BYTES, "Paritone SQL migration file exceeds maximum size: {$file}.");
        $source = file_get_contents($realPath);
        self::ensure(is_string($source), "Paritone SQL migration file not readable: {$file}.");
        self::ensure(trim($source) !== '', "Paritone SQL migration file is empty: {$file}.");
        $actual = hash('sha256', $source);
        self::ensure(hash_equals($expected, $actual), "Paritone SQL migration sha256 mismatch for {$file}: expected {$expected}, actual {$actual}.");

        return $source;
    }

    private static function searchPathIncludesPublic(string $searchPath): bool
    {
        foreach (explode(',', $searchPath) as $segment) {
            $normalized = trim($segment);

            if (strlen($normalized) >= 2 && str_starts_with($normalized, '"') && str_ends_with($normalized, '"')) {
                $normalized = substr($normalized, 1, -1);
            }

            if ($normalized === 'public') {
                return true;
            }
        }

        return false;
    }

    private static function matchString(mixed $value, string $pattern, string $field): string
    {
        self::ensure(is_string($value) && preg_match($pattern, $value) === 1, "Paritone manifest field {$field} is invalid.");

        return $value;
    }

    /** @phpstan-assert true $condition */
    private static function ensure(bool $condition, string $message): void
    {
        if (! $condition) {
            throw InvalidSchemaException::fromProblems([$message]);
        }
    }
}
