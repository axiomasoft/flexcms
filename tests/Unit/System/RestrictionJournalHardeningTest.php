<?php

declare(strict_types=1);

namespace Tests\Unit\System;

use Flex\System\Recovery\Data\RestrictionIntent;
use Flex\System\Recovery\RecoveryException;
use Flex\System\Recovery\RestrictionJournal;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class RestrictionJournalHardeningTest extends TestCase
{
    private const string INSTALL_A = 'inst/a';

    private const string INSTALL_B = 'inst_a';

    private const string EPOCH_1 = '1111111111111111111111111111111111111111111111111111111111111111';

    private const string EPOCH_2 = '2222222222222222222222222222222222222222222222222222222222222222';

    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/flexcms_rj_'.bin2hex(random_bytes(5));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->dir);
        parent::tearDown();
    }

    public function test_installation_directory_uses_sha256_and_prevents_collision_or_traversal(): void
    {
        $journal = new RestrictionJournal($this->dir, str_repeat('s', 32));

        $dirA = $journal->installationDirectory(self::INSTALL_A);
        $dirB = $journal->installationDirectory(self::INSTALL_B);
        $dirTraversal = $journal->installationDirectory('../escape');

        self::assertNotSame($dirA, $dirB);
        self::assertSame($this->dir.'/'.hash('sha256', self::INSTALL_A), $dirA);
        self::assertSame($this->dir.'/'.hash('sha256', '../escape'), $dirTraversal);
        self::assertStringStartsWith($this->dir.'/', $dirTraversal);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', basename($dirTraversal));
    }

    public function test_seed_base_refuses_overwrite_and_advance_epoch_rejects_uncheckpointed_tail(): void
    {
        $secret = str_repeat('s', 32);
        $journal = new RestrictionJournal($this->dir, $secret);
        $baseDigest = hash('sha256', 'base-1');

        $base = $journal->seedBase('inst-1', self::EPOCH_1, 1, $baseDigest);

        try {
            $journal->seedBase('inst-1', self::EPOCH_1, 1, $baseDigest);
            self::fail('Expected seedBase to refuse overwriting an existing base checkpoint.');
        } catch (RecoveryException $e) {
            self::assertSame('base_checkpoint_exists', $e->reasonCode);
        }

        // Write an uncheckpointed record ahead of checkpoint position 1.
        $posPath = $journal->installationDirectory('inst-1').'/pos-00000002.json';
        $rawBytes = json_encode([
            'format' => 'restriction.v1',
            'installationId' => 'inst-1',
            'position' => 2,
            'previous' => 1,
            'previousDigest' => $baseDigest,
            'stage' => 'intent',
            'restoreEpoch' => self::EPOCH_1,
            'changeId' => 'chg-1',
            'siteId' => 'site-1',
            'owner' => 'media',
            'objectRef' => 'obj-1',
            'action' => 'revoke',
            'recordedAt' => '2026-12-31T12:00:00Z',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $digest = hash('sha256', $rawBytes);
        $mac = hash_hmac('sha256', "record.v1\n{$digest}\n{$rawBytes}", $secret);
        file_put_contents($posPath, json_encode([
            'rawBytes' => $rawBytes,
            'digest' => $digest,
            'mac' => $mac,
        ], JSON_THROW_ON_ERROR));

        try {
            $journal->advanceEpoch('inst-1', self::EPOCH_2, $base->position, $base->digest);
            self::fail('Expected advanceEpoch to reject uncheckpointed entry.');
        } catch (RecoveryException $e) {
            self::assertSame('restriction_uncheckpointed_entry', $e->reasonCode);
        }
    }

    public function test_advance_epoch_serializes_with_lock_and_preserves_chain_on_concurrent_begin(): void
    {
        $secret = str_repeat('s', 32);
        $journal = new RestrictionJournal($this->dir, $secret);
        $base = $journal->seedBase('inst-lock', self::EPOCH_1, 1, hash('sha256', 'lock-base'));

        $autoload = var_export(dirname(__DIR__, 3).'/vendor/autoload.php', true);
        $dirExport = var_export($this->dir, true);
        $secretExport = var_export($secret, true);
        $epoch1Export = var_export(self::EPOCH_1, true);
        $epoch2Export = var_export(self::EPOCH_2, true);
        $releaseLockFile = $this->dir.'/barrier-release-lock';
        $allowBeginFile = $this->dir.'/barrier-allow-begin';

        $lockHolderCode = sprintf(
            <<<'PHP'
            require %s;
            $j = new Flex\System\Recovery\RestrictionJournal(%s, %s);
            $dir = $j->installationDirectory('inst-lock');
            $releaseFile = %s;
            $allowBeginFile = %s;
            $wait = static function (string $path): void {
                $deadline = microtime(true) + 10.0;
                while (! is_file($path)) {
                    if (microtime(true) >= $deadline) {
                        fwrite(STDERR, "barrier timeout: {$path}\n");
                        exit(3);
                    }
                    usleep(5000);
                }
            };
            $fp = fopen($dir.'/journal.lock', 'c+b');
            flock($fp, LOCK_EX);
            fwrite(STDOUT, "LOCKED\n");
            fflush(STDOUT);
            $wait($releaseFile);
            flock($fp, LOCK_UN);
            fclose($fp);
            fwrite(STDOUT, "UNLOCKED\n");
            fflush(STDOUT);
            $wait($allowBeginFile);
            try {
                $j->begin(new Flex\System\Recovery\Data\RestrictionIntent(
                    action: 'revoke',
                    changeId: 'chg-race',
                    installationId: 'inst-lock',
                    objectRef: 'obj-race',
                    owner: 'media',
                    recordedAt: '2026-12-31T12:00:00Z',
                    restoreEpoch: %s,
                    siteId: 'site-1',
                ));
                fwrite(STDOUT, "BEGIN_OK\n");
                exit(0);
            } catch (Flex\System\Recovery\RecoveryException $e) {
                fwrite(STDOUT, "BEGIN_ERR:{$e->reasonCode}\n");
                exit(2);
            }
            PHP,
            $autoload,
            $dirExport,
            $secretExport,
            var_export($releaseLockFile, true),
            var_export($allowBeginFile, true),
            $epoch1Export,
        );

        $advancerCode = sprintf(
            <<<'PHP'
            require %s;
            $j = new Flex\System\Recovery\RestrictionJournal(%s, %s);
            fwrite(STDOUT, "ENTERING_ADVANCE\n");
            fflush(STDOUT);
            $updated = $j->advanceEpoch('inst-lock', %s, %d, %s);
            fwrite(STDOUT, "ADVANCED:{$updated->restoreEpoch}\n");
            fflush(STDOUT);
            PHP,
            $autoload,
            $dirExport,
            $secretExport,
            $epoch2Export,
            $base->position,
            var_export($base->digest, true),
        );

        $lockHolder = new Process([PHP_BINARY, '-r', $lockHolderCode]);
        $advancer = new Process([PHP_BINARY, '-r', $advancerCode]);

        try {
            $lockHolder->start();
            self::assertTrue($this->waitForOutput($lockHolder, "LOCKED\n"), 'Timed out waiting for lock holder to acquire LOCK_EX.');

            $advancer->start();
            self::assertTrue($this->waitForOutput($advancer, "ENTERING_ADVANCE\n"), 'Timed out waiting for advancer to start.');

            // Verify lock is genuinely held and advancer has not modified the checkpoint while blocked.
            $lockPath = $journal->installationDirectory('inst-lock').'/journal.lock';
            $probe = fopen($lockPath, 'c+b');
            self::assertNotFalse($probe);
            try {
                self::assertFalse(flock($probe, LOCK_EX | LOCK_NB), 'journal.lock must remain exclusively locked by lock holder.');
            } finally {
                fclose($probe);
            }
            self::assertTrue($advancer->isRunning());
            self::assertStringNotContainsString('ADVANCED:', $advancer->getOutput());
            self::assertSame(self::EPOCH_1, $journal->checkpoint('inst-lock')->restoreEpoch);

            // Release the lock so advancer can finish deterministically before begin() runs.
            file_put_contents($releaseLockFile, 'go');
            $advancer->wait();
            self::assertSame(0, $advancer->getExitCode(), $advancer->getErrorOutput());
            self::assertStringContainsString('ADVANCED:'.self::EPOCH_2, $advancer->getOutput());
            self::assertSame(self::EPOCH_2, $journal->checkpoint('inst-lock')->restoreEpoch);

            // Now let the child run begin() on stale EPOCH_1; it must reject cleanly without corrupting the chain.
            file_put_contents($allowBeginFile, 'go');
            $lockHolder->wait();
            self::assertSame(2, $lockHolder->getExitCode(), $lockHolder->getErrorOutput());
            self::assertStringContainsString('BEGIN_ERR:stale_restore_epoch', $lockHolder->getOutput());
        } finally {
            if ($advancer->isRunning()) {
                $advancer->stop(1);
            }
            if ($lockHolder->isRunning()) {
                $lockHolder->stop(1);
            }
        }

        $journal->assertAvailable('inst-lock');
        self::assertTrue($journal->permits('inst-lock', 'site-1', 'media', 'obj-race'));

        // A subsequent begin on the current epoch works normally.
        $journal->begin(new RestrictionIntent(
            installationId: 'inst-lock',
            restoreEpoch: self::EPOCH_2,
            changeId: 'chg-after',
            siteId: 'site-1',
            owner: 'media',
            objectRef: 'obj-after',
            action: 'revoke',
            recordedAt: '2026-12-31T12:01:00Z',
        ));
        self::assertFalse($journal->permits('inst-lock', 'site-1', 'media', 'obj-after'));
    }

    public function test_simultaneous_advance_epoch_and_begin_preserve_chain_regardless_of_winner(): void
    {
        $secret = str_repeat('s', 32);
        $journal = new RestrictionJournal($this->dir, $secret);
        $base = $journal->seedBase('inst-race', self::EPOCH_1, 1, hash('sha256', 'race-base'));
        $goFile = $this->dir.'/barrier-go';

        $workerCode = sprintf(
            <<<'PHP'
            require %s;
            $j = new Flex\System\Recovery\RestrictionJournal(%s, %s);
            $goFile = %s;
            fwrite(STDOUT, "READY\n");
            fflush(STDOUT);
            $deadline = microtime(true) + 10.0;
            while (! is_file($goFile)) {
                if (microtime(true) >= $deadline) {
                    fwrite(STDERR, "go barrier timeout\n");
                    exit(3);
                }
                usleep(2000);
            }
            try {
                $j->begin(new Flex\System\Recovery\Data\RestrictionIntent(
                    action: 'revoke',
                    changeId: 'chg-race',
                    installationId: 'inst-race',
                    objectRef: 'obj-race',
                    owner: 'media',
                    recordedAt: '2026-12-31T12:00:00Z',
                    restoreEpoch: %s,
                    siteId: 'site-1',
                ));
                fwrite(STDOUT, "RESULT:ok\n");
                exit(0);
            } catch (Flex\System\Recovery\RecoveryException $e) {
                fwrite(STDOUT, "RESULT:{$e->reasonCode}\n");
                exit(2);
            }
            PHP,
            var_export(dirname(__DIR__, 3).'/vendor/autoload.php', true),
            var_export($this->dir, true),
            var_export($secret, true),
            var_export($goFile, true),
            var_export(self::EPOCH_1, true),
        );

        $proc = new Process([PHP_BINARY, '-r', $workerCode]);
        $advanceError = null;
        try {
            $proc->start();
            self::assertTrue($this->waitForOutput($proc, "READY\n"), 'Timed out waiting for race worker.');

            file_put_contents($goFile, 'go');
            try {
                $journal->advanceEpoch('inst-race', self::EPOCH_2, $base->position, $base->digest);
            } catch (RecoveryException $e) {
                $advanceError = $e;
            }
            $proc->wait();
        } finally {
            if ($proc->isRunning()) {
                $proc->stop(1);
            }
        }

        $journal->assertAvailable('inst-race');
        $cp = $journal->checkpoint('inst-race');

        if (! $advanceError instanceof RecoveryException) {
            // advanceEpoch won the lock first; begin() must have been rejected as stale_restore_epoch.
            self::assertSame(2, $proc->getExitCode(), $proc->getErrorOutput());
            self::assertStringContainsString('RESULT:stale_restore_epoch', $proc->getOutput());
            self::assertSame(self::EPOCH_2, $cp->restoreEpoch);
            self::assertSame(1, $cp->position);
            self::assertTrue($journal->permits('inst-race', 'site-1', 'media', 'obj-race'));
        } else {
            // begin() won the lock first; advanceEpoch() must have rejected the moved checkpoint.
            self::assertSame('checkpoint_mismatch', $advanceError->reasonCode);
            self::assertSame(0, $proc->getExitCode(), $proc->getErrorOutput());
            self::assertStringContainsString('RESULT:ok', $proc->getOutput());
            self::assertSame(self::EPOCH_1, $cp->restoreEpoch);
            self::assertSame(2, $cp->position);
            self::assertFalse($journal->permits('inst-race', 'site-1', 'media', 'obj-race'));
        }
    }

    private function waitForOutput(Process $process, string $needle, float $timeoutSeconds = 5.0): bool
    {
        $deadline = microtime(true) + $timeoutSeconds;
        while (! str_contains($process->getOutput(), $needle)) {
            if (! $process->isRunning() || microtime(true) >= $deadline) {
                return false;
            }
            usleep(5000);
        }

        return true;
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $entry) {
            if ($entry instanceof \SplFileInfo) {
                $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
            }
        }
        @rmdir($dir);
    }
}
