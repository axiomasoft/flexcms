<?php

declare(strict_types=1);

namespace Packman\Testkit\Support\Database;

use Packman\Attributes\Api;
use Packman\Testkit\Data\Database\TestDatabaseIdentity;
use Packman\Testkit\Exceptions\Database\UnsafeTestDatabaseException;

/** Refuses destructive test database operations against non-test or production-looking targets. */
#[Api(since: '1.0')]
final class TestDatabaseGuard
{
    /** @var list<string> */
    private const array RESERVED_DATABASES = [
        'postgres',
        'template0',
        'template1',
        'mysql',
        'sys',
        'information_schema',
        'performance_schema',
        'prod',
        'production',
        'staging',
        'live',
        'main',
    ];

    /** @var list<string> */
    private const array SAFE_LOCAL_HOSTS = ['127.0.0.1', 'localhost', '::1', 'postgres', 'pgsql', 'db', 'sqlite'];

    /** @var list<string> */
    private const array DEFAULT_SAFE_SUFFIXES = ['_test', '_testing'];

    /**
     * @param  list<string>|null  $allowedHosts  additional or replacement local/safe hostnames
     * @param  list<string>|null  $allowedSuffixes  accepted database name suffixes (defaults to `_test`, `_testing`)
     */
    public static function assertSafe(
        TestDatabaseIdentity $identity,
        ?bool $optInOverride = null,
        ?array $allowedHosts = null,
        ?array $allowedSuffixes = null,
    ): void {
        $driver = strtolower(trim($identity->driver));
        $database = trim($identity->database);
        $lowerDatabase = strtolower($database);
        $host = strtolower(trim($identity->host));

        if ($driver === 'sqlite' && $database === ':memory:') {
            return;
        }

        if ($database === '') {
            throw UnsafeTestDatabaseException::refused($identity->driver, $identity->host, $identity->database, 'database name cannot be empty');
        }

        if (in_array($lowerDatabase, self::RESERVED_DATABASES, true)) {
            throw UnsafeTestDatabaseException::refused($identity->driver, $identity->host, $identity->database, 'reserved system or production database name is forbidden');
        }

        if (preg_match('/(^|[_.-])(prod|production|live|staging)([_.-]|$)/', $lowerDatabase) === 1) {
            throw UnsafeTestDatabaseException::refused($identity->driver, $identity->host, $identity->database, 'database name matches a production/staging pattern');
        }

        $suffixes = $allowedSuffixes !== null && $allowedSuffixes !== []
            ? array_map(strtolower(...), $allowedSuffixes)
            : self::DEFAULT_SAFE_SUFFIXES;
        $hasTestSuffix = array_any($suffixes, static fn (string $suffix): bool => $suffix !== '' && str_ends_with($lowerDatabase, $suffix));

        if (! $hasTestSuffix) {
            throw UnsafeTestDatabaseException::refused(
                $identity->driver,
                $identity->host,
                $identity->database,
                'database name must end with '.implode(' or ', $suffixes),
            );
        }

        $safeHosts = $allowedHosts !== null
            ? array_map(static fn (string $h): string => strtolower(trim($h)), $allowedHosts)
            : self::SAFE_LOCAL_HOSTS;

        $optIn = $optInOverride ?? DatabaseLaneEnvironment::destructiveOptIn();

        if (! $optIn && $host !== '' && ! in_array($host, $safeHosts, true) && ! str_starts_with($host, '127.')) {
            throw UnsafeTestDatabaseException::refused($identity->driver, $identity->host, $identity->database, 'non-local host requires explicit PACKMAN_TEST_DESTRUCTIVE_OPT_IN=1');
        }
    }

    /**
     * @param  list<string>|null  $allowedHosts
     * @param  list<string>|null  $allowedSuffixes
     */
    public static function assertDestructiveSafe(
        TestDatabaseIdentity $identity,
        ?bool $optInOverride = null,
        ?array $allowedHosts = null,
        ?array $allowedSuffixes = null,
    ): void {
        self::assertSafe($identity, $optInOverride, $allowedHosts, $allowedSuffixes);

        $driver = strtolower(trim($identity->driver));
        $database = trim($identity->database);

        if ($driver === 'sqlite' && $database === ':memory:') {
            return;
        }

        $optIn = $optInOverride ?? DatabaseLaneEnvironment::destructiveOptIn();

        if (! $optIn) {
            throw UnsafeTestDatabaseException::refused(
                $identity->driver,
                $identity->host,
                $identity->database,
                'destructive schema reset requires explicit PACKMAN_TEST_DESTRUCTIVE_OPT_IN=1',
            );
        }
    }
}
