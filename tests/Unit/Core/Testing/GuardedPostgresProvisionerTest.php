<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Testing;

use FlexCMS\Testing\DatabaseCatalog;
use FlexCMS\Testing\GuardedPostgresProvisioner;
use FlexCMS\Testing\PostgresCatalog;
use FlexCMS\Testing\TestEnvironment;
use FlexCMS\Testing\TestGuardConfig;
use FlexCMS\Testing\TestResourceGuard;
use FlexCMS\Testing\TestRunJournal;
use FlexCMS\Testing\UnsafeDatabaseTargetException;
use Illuminate\Foundation\Application;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GuardedPostgresProvisionerTest extends TestCase
{
    public function test_provisioner_uses_flock_in_0700_dir_with_zero_advisory_locks_and_tracks_journal(): void
    {
        $config = TestGuardConfig::forPrefix('unit');
        $prevRunId = getenv($config->runIdEnvVar);
        $prevHosts = getenv($config->allowedDbHostsEnvVar);
        $prevAppEnv = getenv('APP_ENV');
        $hadAppEnvKey = array_key_exists('APP_ENV', $_ENV);
        $prevEnvAppEnv = $_ENV['APP_ENV'] ?? null;

        putenv('APP_ENV=testing');
        $_ENV['APP_ENV'] = 'testing';
        putenv($config->runIdEnvVar.'=1234abcd');
        putenv($config->allowedDbHostsEnvVar.'=127.0.0.1');

        $tmpRoot = sys_get_temp_dir().'/flexcms-prov-'.bin2hex(random_bytes(6));
        mkdir($tmpRoot, 0700);

        $dbName = 'acc_0123456789abcdef_sim_1234abcd';
        $pid = (int) getmypid();
        $expectedTag = $config->ownershipTag('1234abcd', 'account', $pid);
        $commented = new \stdClass;
        $commented->value = false;
        $allSql = [];
        $observedNonBlockingLockInsideCreate = null;

        $journal = new TestRunJournal($config, $tmpRoot);
        $locksDir = $journal->locksDirectory();
        $expectedLockFile = $locksDir.'/'.hash('sha256', "127.0.0.1\0unit\0".$dbName).'.lock';

        $ownerStmt = self::createStub(PDOStatement::class);
        $ownerStmt->method('execute')->willReturn(true);
        $ownerStmt->method('fetch')->willReturnCallback(static function () use ($commented, $expectedTag): array {
            return ['oid' => 777, 'comment' => $commented->value === true ? $expectedTag : null];
        });

        $pdo = self::createStub(PDO::class);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->method('quote')->willReturnCallback(static fn (string $v): string => "'".str_replace("'", "''", $v)."'");
        $pdo->method('prepare')->willReturnCallback(static function (string $sql) use (&$allSql, $ownerStmt): PDOStatement {
            $allSql[] = $sql;

            return $ownerStmt;
        });
        $pdo->method('exec')->willReturnCallback(
            static function (string $sql) use (&$allSql, $commented, &$observedNonBlockingLockInsideCreate, $expectedLockFile): int {
                $allSql[] = $sql;
                if (str_starts_with($sql, 'CREATE DATABASE')) {
                    $probe = fopen($expectedLockFile, 'rb');
                    if (is_resource($probe)) {
                        $observedNonBlockingLockInsideCreate = flock($probe, LOCK_EX | LOCK_NB);
                        if ($observedNonBlockingLockInsideCreate) {
                            flock($probe, LOCK_UN);
                        }
                        fclose($probe);
                    }
                }
                if (str_starts_with($sql, 'COMMENT ON DATABASE')) {
                    $commented->value = true;
                }

                return 0;
            },
        );

        $provisioner = new GuardedPostgresProvisioner(
            $config,
            new PostgresCatalog('127.0.0.1', static fn (): PDO => $pdo),
            $journal,
        );

        try {
            $dirStat = lstat($locksDir);
            self::assertIsArray($dirStat);
            self::assertSame(0040000, $dirStat['mode'] & 0170077);
            self::assertSame(posix_geteuid(), $dirStat['uid']);

            $provisioner->create($dbName);
            self::assertFileExists($expectedLockFile);
            self::assertFalse($observedNonBlockingLockInsideCreate);

            $afterProbe = fopen($expectedLockFile, 'rb');
            self::assertIsResource($afterProbe);
            self::assertTrue(flock($afterProbe, LOCK_EX | LOCK_NB));
            flock($afterProbe, LOCK_UN);
            fclose($afterProbe);

            $entries = iterator_to_array($journal->entries(), preserve_keys: false);
            self::assertCount(2, $entries);
            self::assertSame(0, $entries[0]['oid']);
            self::assertSame(777, $entries[1]['oid']);

            $provisioner->drop($dbName, $dbName);

            foreach ($allSql as $sql) {
                self::assertStringNotContainsStringIgnoringCase('advisory_lock', $sql);
                self::assertStringNotContainsStringIgnoringCase('advisory_unlock', $sql);
                self::assertStringNotContainsStringIgnoringCase('hashtextextended', $sql);
            }
        } finally {
            if ($prevRunId === false) {
                putenv($config->runIdEnvVar);
            } else {
                putenv($config->runIdEnvVar.'='.$prevRunId);
            }
            if ($prevHosts === false) {
                putenv($config->allowedDbHostsEnvVar);
            } else {
                putenv($config->allowedDbHostsEnvVar.'='.$prevHosts);
            }
            if ($prevAppEnv === false) {
                putenv('APP_ENV');
            } else {
                putenv('APP_ENV='.$prevAppEnv);
            }
            if ($hadAppEnvKey) {
                $_ENV['APP_ENV'] = $prevEnvAppEnv;
            } else {
                unset($_ENV['APP_ENV']);
            }
            $journalPath = $journal->path('1234abcd');
            $journalDir = dirname($journalPath);
            $lockFiles = glob($locksDir.'/*.lock');
            foreach (is_array($lockFiles) ? $lockFiles : [] as $f) {
                unlink($f);
            }
            if (is_dir($locksDir)) {
                rmdir($locksDir);
            }
            if (is_file($journalPath)) {
                unlink($journalPath);
            }
            if (is_dir($journalDir)) {
                rmdir($journalDir);
            }
            if (is_dir($tmpRoot)) {
                rmdir($tmpRoot);
            }
        }
    }

    public function test_resource_guard_rejects_foreign_run_and_missing_tag_with_exit_99(): void
    {
        $config = TestGuardConfig::forPrefix('unit');
        $prevRunId = getenv($config->runIdEnvVar);
        $prevHosts = getenv($config->allowedDbHostsEnvVar);
        $prevAppEnv = getenv('APP_ENV');
        $hadAppEnvKey = array_key_exists('APP_ENV', $_ENV);
        $prevEnvAppEnv = $_ENV['APP_ENV'] ?? null;

        putenv('APP_ENV=testing');
        $_ENV['APP_ENV'] = 'testing';
        putenv($config->runIdEnvVar.'=1234abcd');
        putenv($config->allowedDbHostsEnvVar.'=127.0.0.1');

        try {
            $catalog = new class implements DatabaseCatalog
            {
                public function host(): string
                {
                    return '127.0.0.1';
                }

                public function ownership(string $database): array
                {
                    return ['oid' => 101, 'comment' => 'unit-test-run:00000000:kind=cp:pid=123'];
                }
            };

            $guard = new TestResourceGuard($config, $catalog);

            try {
                $guard->assertOwnedDestructiveTarget('unit_test_1234abcd_cp');
                self::fail('Expected UnsafeDatabaseTargetException for foreign run comment.');
            } catch (UnsafeDatabaseTargetException $e) {
                self::assertSame(99, $e->getCode());
            }

            try {
                TestResourceGuard::assertConfirmed('db_a', 'db_b');
                self::fail('Expected confirmation mismatch failure.');
            } catch (UnsafeDatabaseTargetException $e) {
                self::assertSame(99, $e->getCode());
            }
        } finally {
            if ($prevRunId === false) {
                putenv($config->runIdEnvVar);
            } else {
                putenv($config->runIdEnvVar.'='.$prevRunId);
            }
            if ($prevHosts === false) {
                putenv($config->allowedDbHostsEnvVar);
            } else {
                putenv($config->allowedDbHostsEnvVar.'='.$prevHosts);
            }
            if ($prevAppEnv === false) {
                putenv('APP_ENV');
            } else {
                putenv('APP_ENV='.$prevAppEnv);
            }
            if ($hadAppEnvKey) {
                $_ENV['APP_ENV'] = $prevEnvAppEnv;
            } else {
                unset($_ENV['APP_ENV']);
            }
        }
    }

    public function test_journal_recovers_from_torn_record(): void
    {
        $root = sys_get_temp_dir().'/flexcms-journal-'.bin2hex(random_bytes(6));
        mkdir($root, 0700);
        $journal = new TestRunJournal(TestGuardConfig::forPrefix('unit'), $root);
        $path = $journal->path('1234abcd');
        try {
            self::assertSame([], iterator_to_array($journal->entries()));
            $journal->append('1234abcd', 'unit_test_1234abcd_cp', 13123, 4242, '127.0.0.1');
            file_put_contents($path, '{"torn"', FILE_APPEND);
            $journal->append('1234abcd', 'unit_test_1234abcd_tpl_v1', 13124, 4242, '127.0.0.1');
            $records = iterator_to_array($journal->entries(), preserve_keys: false);
            self::assertCount(2, $records);
            self::assertSame(13123, $records[0]['oid']);
            self::assertSame(13124, $records[1]['oid']);
        } finally {
            if (is_file($path)) {
                unlink($path);
                rmdir(dirname($path));
            }
            rmdir($root);
        }
    }

    public function test_environment_rejects_non_isolated_unit_mode_config(): void
    {
        $scratch = sys_get_temp_dir().'/flexcms-env-'.bin2hex(random_bytes(6));
        mkdir($scratch, 0700);
        $app = new Application($scratch);
        $prevUnit = getenv('CHASSIS_UNIT_TEST');
        $prevDbHost = getenv('DB_HOST');
        $prevEnvDbHost = $_ENV['DB_HOST'] ?? null;
        $hadDbHost = array_key_exists('DB_HOST', $_ENV);

        putenv('CHASSIS_UNIT_TEST=1');
        putenv('DB_HOST=prod-db.example');
        $_ENV['DB_HOST'] = 'prod-db.example';

        try {
            $this->expectException(RuntimeException::class);
            TestEnvironment::configure($app, TestGuardConfig::forPrefix('flexcms'));
        } finally {
            $prevUnit === false ? putenv('CHASSIS_UNIT_TEST') : putenv('CHASSIS_UNIT_TEST='.$prevUnit);
            $prevDbHost === false ? putenv('DB_HOST') : putenv('DB_HOST='.$prevDbHost);
            if ($hadDbHost) {
                $_ENV['DB_HOST'] = $prevEnvDbHost;
            } else {
                unset($_ENV['DB_HOST']);
            }
            rmdir($scratch);
        }
    }
}
