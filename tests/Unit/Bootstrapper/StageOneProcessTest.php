<?php

declare(strict_types=1);

namespace Tests\Unit\Bootstrapper;

use FilesystemIterator;
use Flex\Bootstrapper\BootstrapException;
use Flex\Bootstrapper\Data\ConfigurationRef;
use Flex\Bootstrapper\Data\LockHandle;
use Flex\Bootstrapper\Data\VerifiedTree;
use Flex\Bootstrapper\ReleaseLock;
use Flex\Bootstrapper\StageOne;
use Flex\Trust\Clients\Data\InstallLocation;
use Flex\Trust\Clients\SecretScrubber;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class StageOneProcessTest extends TestCase
{
    private string $tmpDir = '';

    private ?ReleaseLock $releaseLock = null;

    private ?LockHandle $lockHandle = null;

    private ?InstallLocation $location = null;

    private ?VerifiedTree $tree = null;

    private ?ConfigurationRef $config = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpDir = sys_get_temp_dir().'/flexcms_r21_stage1_'.bin2hex(random_bytes(4));
        $treeDir = $this->tmpDir.'/tree';
        mkdir($treeDir.'/vendor', 0700, true);
        file_put_contents($treeDir.'/artisan', "<?php\n");
        file_put_contents($treeDir.'/vendor/autoload.php', "<?php\n");

        $this->location = new InstallLocation($this->tmpDir.'/install');
        $this->releaseLock = new ReleaseLock;
        $this->lockHandle = $this->releaseLock->acquire($this->location, 'op-stage1-test');

        $digest = str_repeat('a', 64);
        $this->tree = new VerifiedTree(
            attemptDir: $treeDir,
            treeDir: $treeDir,
            releaseId: 'rel-r21-test',
            manifestDigest: $digest,
            artifactDigest: $digest,
            treeDigest: $digest,
            fileCount: 2,
            totalBytes: 12,
            fileDigests: [],
        );
        $this->config = new ConfigurationRef(
            configPath: $this->location->sharedConfigPath(),
            appKeyPath: $this->location->appKeyPath(),
            configDigest: $digest,
            appKeyFingerprint: str_repeat('b', 16),
            createdNewKey: false,
        );
    }

    protected function tearDown(): void
    {
        if ($this->lockHandle instanceof LockHandle && $this->releaseLock instanceof ReleaseLock) {
            $this->releaseLock->release($this->lockHandle);
            $this->lockHandle = null;
        }
        $this->removeDir($this->tmpDir);
        parent::tearDown();
    }

    /**
     * @return array{0: ReleaseLock, 1: LockHandle, 2: InstallLocation, 3: VerifiedTree, 4: ConfigurationRef}
     */
    private function fixture(): array
    {
        return [
            $this->releaseLock ?? throw new \LogicException('Missing release lock.'),
            $this->lockHandle ?? throw new \LogicException('Missing lock handle.'),
            $this->location ?? throw new \LogicException('Missing location.'),
            $this->tree ?? throw new \LogicException('Missing tree.'),
            $this->config ?? throw new \LogicException('Missing config.'),
        ];
    }

    public function test_child_writing_one_mib_to_stderr_finishes_and_caps_captured_output(): void
    {
        [$releaseLock, $lock, $location, $tree, $config] = $this->fixture();
        $operationId = 'op-stage1-test';
        $payload = json_encode([
            'ok' => true,
            'operationId' => $operationId,
            'stage1CommitToken' => 'commit_token_123456',
        ], JSON_THROW_ON_ERROR);

        $childCode = sprintf(
            'fwrite(STDERR, str_repeat("E", 524288)); echo %s; fwrite(STDERR, str_repeat("F", 524288));',
            var_export($payload, true),
        );

        $stageOne = new StageOne($releaseLock, timeoutSeconds: 10.0, maxCaptureBytes: 65_536);
        $result = $stageOne->start(
            tree: $tree,
            operationId: $operationId,
            config: $config,
            location: $location,
            lock: $lock,
            scrubber: new SecretScrubber([]),
            overrideCommand: [PHP_BINARY, '-r', $childCode],
        );

        self::assertTrue($result->succeeded);
        self::assertSame(0, $result->exitCode);
        self::assertSame('commit_token_123456', $result->stage1CommitToken);
        self::assertLessThanOrEqual(65_536 + 1024, strlen($result->sanitizedOutput));
    }

    public function test_failed_child_reports_its_output_without_secrets(): void
    {
        [$releaseLock, $lock, $location, $tree, $config] = $this->fixture();

        try {
            (new StageOne($releaseLock, timeoutSeconds: 10.0))->start(
                tree: $tree,
                operationId: 'op-stage1-test',
                config: $config,
                location: $location,
                lock: $lock,
                scrubber: new SecretScrubber(['top-secret-value']),
                overrideCommand: [PHP_BINARY, '-r', 'echo "fpm_unavailable top-secret-value"; exit(7);'],
            );
            self::fail('Expected stage1_execution_failed BootstrapException.');
        } catch (BootstrapException $e) {
            self::assertSame('stage1_execution_failed', $e->errorCode);
            self::assertSame(7, $e->context['exitCode'] ?? null);
            self::assertStringContainsString('fpm_unavailable', (string) ($e->context['output'] ?? ''));
            self::assertStringNotContainsString('top-secret-value', (string) ($e->context['output'] ?? ''));
        }
    }

    public function test_sleeping_child_ends_with_stage1_timeout(): void
    {
        [$releaseLock, $lock, $location, $tree, $config] = $this->fixture();
        $stageOne = new StageOne($releaseLock, timeoutSeconds: 0.5, maxCaptureBytes: 65_536);
        $startedAt = hrtime(true);

        try {
            $stageOne->start(
                tree: $tree,
                operationId: 'op-stage1-test',
                config: $config,
                location: $location,
                lock: $lock,
                scrubber: new SecretScrubber([]),
                overrideCommand: [PHP_BINARY, '-r', 'sleep(30);'],
            );
            self::fail('Expected stage1_timeout BootstrapException.');
        } catch (BootstrapException $e) {
            self::assertSame('stage1_handoff', $e->stage);
            self::assertSame('stage1_timeout', $e->errorCode);
        }

        $elapsedSeconds = (hrtime(true) - $startedAt) / 1_000_000_000;
        self::assertLessThan(5.0, $elapsedSeconds);
    }

    public function test_child_closing_pipes_then_sleeping_ends_with_stage1_timeout(): void
    {
        [$releaseLock, $lock, $location, $tree, $config] = $this->fixture();
        $stageOne = new StageOne($releaseLock, timeoutSeconds: 0.5, maxCaptureBytes: 65_536);
        $startedAt = hrtime(true);

        try {
            $stageOne->start(
                tree: $tree,
                operationId: 'op-stage1-test',
                config: $config,
                location: $location,
                lock: $lock,
                scrubber: new SecretScrubber([]),
                overrideCommand: [PHP_BINARY, '-r', 'fclose(STDOUT); fclose(STDERR); sleep(30);'],
            );
            self::fail('Expected stage1_timeout BootstrapException.');
        } catch (BootstrapException $e) {
            self::assertSame('stage1_handoff', $e->stage);
            self::assertSame('stage1_timeout', $e->errorCode);
        }

        $elapsedSeconds = (hrtime(true) - $startedAt) / 1_000_000_000;
        self::assertLessThan(5.0, $elapsedSeconds);
    }

    public function test_child_exceeding_stdout_capture_cap_fails_closed(): void
    {
        [$releaseLock, $lock, $location, $tree, $config] = $this->fixture();
        $stageOne = new StageOne($releaseLock, timeoutSeconds: 10.0, maxCaptureBytes: 4096);

        try {
            $stageOne->start(
                tree: $tree,
                operationId: 'op-stage1-test',
                config: $config,
                location: $location,
                lock: $lock,
                scrubber: new SecretScrubber([]),
                overrideCommand: [PHP_BINARY, '-r', 'echo str_repeat("O", 131072);'],
            );
            self::fail('Expected stage1_output_limit_exceeded BootstrapException.');
        } catch (BootstrapException $e) {
            self::assertSame('stage1_handoff', $e->stage);
            self::assertSame('stage1_output_limit_exceeded', $e->errorCode);
        }
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if (! $item instanceof SplFileInfo) {
                continue;
            }
            if ($item->isDir() && ! $item->isLink()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }
}
