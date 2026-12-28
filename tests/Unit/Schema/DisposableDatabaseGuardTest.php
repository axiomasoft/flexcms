<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use FlexCMS\Delivery\Schema\DisposableDatabaseGuard;
use FlexCMS\Delivery\Schema\Exceptions\UnsafeDatabaseResetException;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;

#[CoversClass(DisposableDatabaseGuard::class)]
final class DisposableDatabaseGuardTest extends TestCase
{
    public function test_allows_verified_disposable_database_and_resets_public_schema(): void
    {
        $guard = new DisposableDatabaseGuard('testing', 'tmp_flex_', ['tmp_flex_app', 'tmp_flex_ctrl']);
        /** @var list<string> $statements */
        $statements = [];
        $conn = $this->fakeConnection('tmp_flex_app', $statements);

        self::assertSame('tmp_flex_app', $guard->assertDisposable($conn, 'tmp_flex_app'));

        $guard->resetPublicSchema($conn, 'tmp_flex_app');
        self::assertSame([
            'DROP SCHEMA IF EXISTS public CASCADE',
            'CREATE SCHEMA public',
        ], $statements);
    }

    public function test_rejects_unsafe_environment_marker_allowlist_or_database_mismatch(): void
    {
        $cases = [
            ['disposable_guard_env', new DisposableDatabaseGuard('production', 'tmp_', ['tmp_db']), 'tmp_db', 'tmp_db'],
            ['disposable_guard_env', new DisposableDatabaseGuard('', 'tmp_', ['tmp_db']), 'tmp_db', 'tmp_db'],
            ['disposable_guard_marker', new DisposableDatabaseGuard('testing', '', ['tmp_db']), 'tmp_db', 'tmp_db'],
            ['disposable_guard_marker', new DisposableDatabaseGuard('testing', 't_', ['t_db']), 't_db', 't_db'],
            ['disposable_guard_marker', new DisposableDatabaseGuard('testing', 'tmp_', []), 'tmp_db', 'tmp_db'],
            ['disposable_guard_database', new DisposableDatabaseGuard('testing', 'tmp_', ['tmp_db']), 'tmp_db', 'other_db'],
            ['disposable_guard_database', new DisposableDatabaseGuard('testing', 'tmp_', ['prod_db']), 'prod_db', 'prod_db'],
            ['disposable_guard_database', new DisposableDatabaseGuard('testing', 'tmp_', ['tmp_other']), 'tmp_db', 'tmp_db'],
        ];

        foreach ($cases as [$expectedCode, $guard, $expectedDb, $actualDb]) {
            /** @var list<string> $statements */
            $statements = [];
            $conn = $this->fakeConnection($actualDb, $statements);
            try {
                $guard->resetPublicSchema($conn, $expectedDb);
                self::fail("Expected UnsafeDatabaseResetException with errorCode '{$expectedCode}'.");
            } catch (UnsafeDatabaseResetException $e) {
                self::assertSame($expectedCode, $e->errorCode);
                self::assertSame([], $statements, 'No destructive SQL may execute when guard rejects.');
            }
        }
    }

    /**
     * Minimal in-memory Illuminate\Database\Connection stub so the real DisposableDatabaseGuard
     * runs with zero PostgreSQL sockets or network access.
     *
     * @param  list<string>  $statements
     */
    private function fakeConnection(string $databaseName, array &$statements): Connection
    {
        return new class($databaseName, $statements) extends Connection
        {
            /** @param list<string> $statements */
            public function __construct(private readonly string $currentDb, private array &$statements)
            {
                parent::__construct(static fn (): never => throw new \RuntimeException('No PDO connection allowed in unit test.'));
            }

            /** @param array<int|string, mixed> $bindings */
            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                $row = new stdClass;
                $row->db = $this->currentDb;

                return $row;
            }

            /** @param array<int|string, mixed> $bindings */
            public function statement($query, $bindings = []): bool
            {
                $this->statements[] = $query;

                return true;
            }
        };
    }
}
