<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use FlexCMS\Delivery\Schema\Exceptions\UnsafeDatabaseResetException;
use Illuminate\Database\Connection;

/**
 * Protects destructive stand database operations (DROP SCHEMA / reset) behind an explicit
 * disposable-environment marker, APP_ENV=testing check, allowlist, and live current_database() verification.
 */
final readonly class DisposableDatabaseGuard
{
    public const string ENV_MARKER = 'FLEXCMS_DISPOSABLE_DB_MARKER';

    public const string ENV_ALLOWLIST = 'FLEXCMS_DISPOSABLE_DBS';

    /** @param list<string> $allowedDatabases */
    public function __construct(
        private string $appEnv,
        private string $markerPrefix,
        private array $allowedDatabases,
    ) {}

    public static function fromEnvironment(): self
    {
        $appEnv = (string) getenv('APP_ENV');
        $marker = trim((string) getenv(self::ENV_MARKER));
        $rawList = trim((string) getenv(self::ENV_ALLOWLIST));
        $allowed = $rawList === ''
            ? []
            : array_values(array_filter(array_map('trim', explode(',', $rawList)), static fn (string $v): bool => $v !== ''));

        return new self($appEnv, $marker, $allowed);
    }

    /**
     * Verifies all safety invariants against the live PostgreSQL connection BEFORE any destructive SQL runs.
     *
     * @throws UnsafeDatabaseResetException
     */
    public function assertDisposable(Connection $connection, string $expectedDatabase): string
    {
        if ($this->appEnv !== 'testing') {
            throw new UnsafeDatabaseResetException(
                'disposable_guard_env',
                "Refusing destructive DB operation outside APP_ENV=testing (got '{$this->appEnv}').",
                ['appEnv' => $this->appEnv],
            );
        }

        if ($this->markerPrefix === '' || strlen($this->markerPrefix) < 3) {
            throw new UnsafeDatabaseResetException(
                'disposable_guard_marker',
                'Refusing destructive DB operation without explicit disposable marker prefix.',
                ['markerPrefix' => $this->markerPrefix],
            );
        }

        if ($this->allowedDatabases === []) {
            throw new UnsafeDatabaseResetException(
                'disposable_guard_marker',
                'Refusing destructive DB operation with empty disposable DB allowlist.',
            );
        }

        $row = $connection->selectOne('SELECT current_database() AS db', [], false);
        $actualDatabase = is_object($row) && isset($row->db) && is_string($row->db) ? $row->db : '';

        if ($actualDatabase === '' || $actualDatabase !== $expectedDatabase) {
            throw new UnsafeDatabaseResetException(
                'disposable_guard_database',
                "current_database() '{$actualDatabase}' does not match expected '{$expectedDatabase}'.",
                ['actual' => $actualDatabase, 'expected' => $expectedDatabase],
            );
        }

        if (! str_starts_with($actualDatabase, $this->markerPrefix)) {
            throw new UnsafeDatabaseResetException(
                'disposable_guard_database',
                "Database '{$actualDatabase}' does not carry disposable marker prefix '{$this->markerPrefix}'.",
                ['actual' => $actualDatabase, 'markerPrefix' => $this->markerPrefix],
            );
        }

        if (! in_array($actualDatabase, $this->allowedDatabases, true)) {
            throw new UnsafeDatabaseResetException(
                'disposable_guard_database',
                "Database '{$actualDatabase}' is not listed in disposable allowlist.",
                ['actual' => $actualDatabase, 'allowed' => $this->allowedDatabases],
            );
        }

        return $actualDatabase;
    }

    /**
     * Resets the public schema of a verified disposable PostgreSQL database.
     *
     * @throws UnsafeDatabaseResetException
     */
    public function resetPublicSchema(Connection $connection, string $expectedDatabase): void
    {
        $this->assertDisposable($connection, $expectedDatabase);
        $connection->statement('DROP SCHEMA IF EXISTS public CASCADE');
        $connection->statement('CREATE SCHEMA public');
    }
}
