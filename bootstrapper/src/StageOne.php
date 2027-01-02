<?php

declare(strict_types=1);

namespace Flex\Bootstrapper;

use Flex\Bootstrapper\Data\ConfigurationRef;
use Flex\Bootstrapper\Data\LockHandle;
use Flex\Bootstrapper\Data\StageResult;
use Flex\Bootstrapper\Data\VerifiedTree;
use Flex\Trust\Clients\Data\InstallLocation;
use Flex\Trust\Clients\SecretScrubber;
use Flex\Trust\Verify\CanonicalJson;
use Flex\Trust\Verify\TrustException;
use InvalidArgumentException;

final readonly class StageOne
{
    public const float DEFAULT_TIMEOUT_SECONDS = 300.0;

    public const int DEFAULT_MAX_CAPTURE_BYTES = 262_144;

    private const int READ_CHUNK_BYTES = 65_536;

    private const int SELECT_SLICE_NS = 100_000_000;

    public function __construct(
        private ReleaseLock $releaseLock = new ReleaseLock,
        private float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        private int $maxCaptureBytes = self::DEFAULT_MAX_CAPTURE_BYTES,
    ) {
        if ($this->timeoutSeconds <= 0.0) {
            throw new InvalidArgumentException('StageOne timeoutSeconds must be greater than zero.');
        }
        if ($this->maxCaptureBytes <= 0) {
            throw new InvalidArgumentException('StageOne maxCaptureBytes must be greater than zero.');
        }
    }

    /**
     * Hands off ONLY verified tree, operationId, and protected config reference to a fresh child CLI process.
     * Stage 0 parent process never loads vendor/autoload.php.
     *
     * @param  list<string>|null  $overrideCommand
     */
    public function start(
        VerifiedTree $tree,
        string $operationId,
        ConfigurationRef $config,
        InstallLocation $location,
        LockHandle $lock,
        SecretScrubber $scrubber,
        ?array $overrideCommand = null,
        ?string $expectedPostconditionDigest = null,
    ): StageResult {
        $this->releaseLock->verify($lock);

        if (! is_dir($tree->treeDir) || ! is_file($tree->treeDir.'/artisan') || ! is_file($tree->treeDir.'/vendor/autoload.php')) {
            throw new BootstrapException(
                'stage1_handoff',
                'unverified_tree_handoff_blocked',
                'Cannot hand off to Stage 1: verified tree lacks artisan or vendor/autoload.php.',
                'reverify_staging_tree',
            );
        }

        $command = $overrideCommand ?? [
            PHP_BINARY, '-d', 'memory_limit=512M', '-d', 'display_errors=stderr',
            $tree->treeDir.'/artisan',
            'flexcms:install-stage1',
            '--operation-id='.$operationId,
            '--config-ref='.$config->configPath,
            '--state-dir='.$location->privateDir,
            '--tree-digest='.$tree->treeDigest,
            '--release-id='.$tree->releaseId,
        ];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $pathEnv = getenv('PATH');
        $env = [
            'PATH' => is_string($pathEnv) && $pathEnv !== '' ? $pathEnv : '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'FLEXCMS_OPERATION_ID' => $operationId,
            'FLEXCMS_CONFIG_REF' => $config->configPath,
            'FLEXCMS_PRIVATE_STATE_DIR' => $location->privateDir,
            'FLEXCMS_RELEASE_ID' => $tree->releaseId,
            'FLEXCMS_TREE_DIGEST' => $tree->treeDigest,
            'FLEXCMS_LOCK_TOKEN' => $lock->token,
        ];

        $proc = @proc_open($command, $descriptors, $pipes, $tree->treeDir, $env);
        if (! is_resource($proc)) {
            throw new BootstrapException(
                'stage1_handoff',
                'stage1_spawn_failed',
                'Unable to spawn isolated Stage 1 CLI process.',
                'check_php_binary_and_permissions',
            );
        }

        [$stdout, $stderr, $exitCode, $stdoutTruncated] = $this->drainProcess($proc, $pipes);

        $sanitized = $scrubber->scrub(trim($stdout.($stderr !== '' ? "\n".$stderr : '')));

        if ($exitCode !== 0) {
            throw new BootstrapException(
                'stage1_handoff',
                'stage1_execution_failed',
                "Stage 1 CLI process exited with code {$exitCode}.",
                'inspect_stage1_diagnostics_and_resume',
                // Without the output an operator cannot tell a wrong password from a missing extension.
                ['exitCode' => $exitCode, 'output' => mb_strcut($sanitized, -4_000)],
            );
        }

        if ($stdoutTruncated) {
            throw new BootstrapException(
                'stage1_handoff',
                'stage1_output_limit_exceeded',
                "Stage 1 CLI stdout exceeded capture limit ({$this->maxCaptureBytes} bytes).",
                'inspect_stage1_diagnostics_and_resume',
                ['maxCaptureBytes' => $this->maxCaptureBytes],
            );
        }

        // STRICT structured Stage 1 handoff result validation (T05-R1-12)
        $trimmedOut = trim($stdout);
        if ($trimmedOut === '') {
            throw new BootstrapException(
                'stage1_handoff',
                'stage1_invalid_result',
                'Stage 1 CLI exited 0 without returning a structured JSON handoff result.',
                'inspect_stage1_diagnostics_and_resume',
            );
        }

        try {
            $parsedShape = CanonicalJson::decodeStrictWithShape($trimmedOut);
        } catch (TrustException $e) {
            throw new BootstrapException(
                'stage1_handoff',
                'stage1_invalid_result',
                'Stage 1 CLI output is not valid strict JSON.',
                'inspect_stage1_diagnostics_and_resume',
                [],
                $e,
            );
        }

        $parsed = $parsedShape['value'];
        if (! CanonicalJson::isJsonObject($parsed, $parsedShape['types'], '')) {
            throw new BootstrapException(
                'stage1_handoff',
                'stage1_invalid_result',
                'Stage 1 CLI result must be a JSON object.',
                'inspect_stage1_diagnostics_and_resume',
            );
        }

        if (($parsed['ok'] ?? null) !== true) {
            throw new BootstrapException(
                'stage1_handoff',
                'stage1_result_not_ok',
                'Stage 1 CLI structured result did not confirm ok=true.',
                'inspect_stage1_diagnostics_and_resume',
            );
        }

        if (($parsed['operationId'] ?? null) !== $operationId) {
            throw new BootstrapException(
                'stage1_handoff',
                'stage1_operation_mismatch',
                'Stage 1 CLI result operationId does not match active Stage 0 operationId.',
                'inspect_stage1_diagnostics_and_resume',
            );
        }

        $commitToken = $parsed['stage1CommitToken'] ?? null;
        if (! is_string($commitToken) || preg_match('/^[a-zA-Z0-9._-]{8,128}$/', $commitToken) !== 1) {
            throw new BootstrapException(
                'stage1_handoff',
                'stage1_missing_commit_token',
                'Stage 1 CLI result missing valid stage1CommitToken.',
                'inspect_stage1_diagnostics_and_resume',
            );
        }

        if ($expectedPostconditionDigest !== null) {
            $reportedPost = $parsed['postconditionDigest'] ?? null;
            if (! is_string($reportedPost) || ! hash_equals($expectedPostconditionDigest, $reportedPost)) {
                throw new BootstrapException(
                    'stage1_handoff',
                    'stage1_postcondition_mismatch',
                    'Stage 1 CLI result postconditionDigest does not match verified Stage 0 postcondition.',
                    'inspect_stage1_diagnostics_and_resume',
                );
            }
        }

        return new StageResult(
            succeeded: true,
            exitCode: $exitCode,
            operationId: $operationId,
            treeDir: $tree->treeDir,
            configPath: $config->configPath,
            stage1CommitToken: $commitToken,
            sanitizedOutput: $sanitized,
        );
    }

    /**
     * Concurrently drains stdout and stderr with non-blocking `stream_select`, caps captured
     * bytes per pipe while continuing to drain so verbose children never deadlock, and enforces
     * an overall wall-clock deadline that terminates runaway child processes.
     *
     * @param  resource  $proc
     * @param  array<int, resource>  $pipes
     * @return array{0: string, 1: string, 2: int, 3: bool}
     */
    private function drainProcess($proc, array $pipes): array
    {
        if (isset($pipes[0])) {
            fclose($pipes[0]);
        }

        /** @var array<int, resource> $openStreams */
        $openStreams = [];
        foreach ([1, 2] as $fd) {
            if (isset($pipes[$fd])) {
                stream_set_blocking($pipes[$fd], false);
                $openStreams[$fd] = $pipes[$fd];
            }
        }

        $buffers = [1 => '', 2 => ''];
        $truncated = [1 => false, 2 => false];
        $deadlineNs = (int) hrtime(true) + (int) ceil($this->timeoutSeconds * 1_000_000_000);
        $timedOut = false;

        while ($openStreams !== []) {
            $remainingNs = $deadlineNs - (int) hrtime(true);
            if ($remainingNs <= 0) {
                $timedOut = true;
                break;
            }

            $waitNs = min($remainingNs, self::SELECT_SLICE_NS);
            $read = array_values($openStreams);
            $write = null;
            $except = null;

            $ready = @stream_select(
                $read,
                $write,
                $except,
                intdiv($waitNs, 1_000_000_000),
                intdiv($waitNs % 1_000_000_000, 1_000),
            );

            if ($ready === false) {
                continue;
            }

            foreach ($read as $stream) {
                $fd = isset($openStreams[1]) && $stream === $openStreams[1] ? 1 : 2;
                $chunk = fread($stream, self::READ_CHUNK_BYTES);
                if ($chunk === false || $chunk === '') {
                    if (feof($stream)) {
                        fclose($stream);
                        unset($openStreams[$fd]);
                    }

                    continue;
                }

                $remainingCap = $this->maxCaptureBytes - strlen($buffers[$fd]);
                if ($remainingCap > 0) {
                    $buffers[$fd] .= substr($chunk, 0, $remainingCap);
                }
                if (strlen($chunk) > $remainingCap) {
                    $truncated[$fd] = true;
                }

                if (feof($stream)) {
                    fclose($stream);
                    unset($openStreams[$fd]);
                }
            }
        }

        $capturedExitCode = -1;
        if (! $timedOut) {
            while (true) {
                $status = proc_get_status($proc);
                if (! $status['running']) {
                    $capturedExitCode = $status['exitcode'];
                    break;
                }
                if ($deadlineNs - (int) hrtime(true) <= 0) {
                    $timedOut = true;
                    break;
                }
                usleep(10_000);
            }
        }

        foreach ($openStreams as $stream) {
            fclose($stream);
        }

        if ($timedOut) {
            $this->terminateProcess($proc);

            throw new BootstrapException(
                'stage1_handoff',
                'stage1_timeout',
                sprintf('Stage 1 CLI process timed out after %.2f seconds.', $this->timeoutSeconds),
                'inspect_stage1_diagnostics_and_resume',
                ['timeoutSeconds' => $this->timeoutSeconds],
            );
        }

        $closeCode = proc_close($proc);
        $exitCode = $capturedExitCode >= 0 ? $capturedExitCode : $closeCode;

        return [$buffers[1], $buffers[2], $exitCode, $truncated[1]];
    }

    /**
     * @param  resource  $proc
     */
    private function terminateProcess($proc): void
    {
        @proc_terminate($proc, 15);
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $status = proc_get_status($proc);
            if (! $status['running']) {
                proc_close($proc);

                return;
            }
            usleep(20_000);
        }

        @proc_terminate($proc, 9);
        proc_close($proc);
    }
}
