<?php

declare(strict_types=1);

namespace FlexCMS\Bootstrapper;

use FlexCMS\Bootstrapper\Data\ConfigurationRef;
use FlexCMS\Bootstrapper\Data\LockHandle;
use FlexCMS\Bootstrapper\Data\StageResult;
use FlexCMS\Bootstrapper\Data\VerifiedTree;
use FlexCMS\Trust\Clients\Data\InstallLocation;
use FlexCMS\Trust\Clients\SecretScrubber;
use FlexCMS\Trust\Verify\CanonicalJson;
use FlexCMS\Trust\Verify\TrustException;

final readonly class StageOne
{
    public function __construct(
        private ReleaseLock $releaseLock = new ReleaseLock,
    ) {}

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

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        $sanitized = $scrubber->scrub(trim($stdout.($stderr !== '' ? "\n".$stderr : '')));

        if ($exitCode !== 0) {
            throw new BootstrapException(
                'stage1_handoff',
                'stage1_execution_failed',
                "Stage 1 CLI process exited with code {$exitCode}.",
                'inspect_stage1_diagnostics_and_resume',
                ['exitCode' => $exitCode],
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
}
