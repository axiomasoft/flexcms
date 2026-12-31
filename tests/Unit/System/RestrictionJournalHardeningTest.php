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

        $workerCode = sprintf(
            <<<'PHP'
            require %s;
            $j = new Flex\System\Recovery\RestrictionJournal(%s, %s);
            $dir = $j->installationDirectory('inst-lock');
            $fp = fopen($dir.'/journal.lock', 'c+b');
            flock($fp, LOCK_EX);
            fwrite(STDOUT, "LOCKED\n");
            fflush(STDOUT);
            usleep(250000);
            flock($fp, LOCK_UN);
            fclose($fp);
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
            PHP,
            var_export(dirname(__DIR__, 3).'/vendor/autoload.php', true),
            var_export($this->dir, true),
            var_export($secret, true),
            var_export(self::EPOCH_1, true),
        );

        $proc = new Process([PHP_BINARY, '-r', $workerCode]);
        $proc->start();
        $deadline = microtime(true) + 5.0;
        while (! str_contains($proc->getOutput(), 'LOCKED') && microtime(true) < $deadline) {
            usleep(10000);
        }
        self::assertStringContainsString('LOCKED', $proc->getOutput());

        $start = microtime(true);
        // Must wait for the lock held by the child process.
        $updated = $journal->advanceEpoch('inst-lock', self::EPOCH_2, $base->position, $base->digest);
        $elapsed = microtime(true) - $start;
        self::assertGreaterThanOrEqual(0.15, $elapsed);
        self::assertSame(self::EPOCH_2, $updated->restoreEpoch);

        $proc->wait();
        // Child's begin() must see the new epoch and fail cleanly without corrupting the chain.
        self::assertNotSame(0, $proc->getExitCode());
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
