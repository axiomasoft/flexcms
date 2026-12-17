<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap;

use FlexCMS\Delivery\Bootstrap\Data\ConfigurationRef;
use FlexCMS\Delivery\Bootstrap\Data\InstallLocation;
use FlexCMS\Delivery\Bootstrap\Data\LockHandle;
use FlexCMS\Delivery\Bootstrap\Data\StageResult;
use FlexCMS\Delivery\Bootstrap\Data\VerifiedTree;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\TrustException;

final readonly class StageOne
{
    public function __construct(
        private ReleaseLock $releaseLock = new ReleaseLock(),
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
            PHP_BINARY,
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

        $env = [
            'PATH' => (string) (getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin'),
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
        $commitToken = null;
        $trimmedOut = trim($stdout);
        if ($trimmedOut !== '') {
            try {
                $parsed = CanonicalJson::decodeStrict($trimmedOut);
                if (is_array($parsed) && isset($parsed['stage1CommitToken']) && is_string($parsed['stage1CommitToken'])) {
                    $commitToken = $parsed['stage1CommitToken'];
                }
            } catch (TrustException) {
                // Non-JSON output is still allowed if exit code is 0
            }
        }

        if ($exitCode !== 0) {
            throw new BootstrapException(
                'stage1_handoff',
                'stage1_execution_failed',
                "Stage 1 CLI process exited with code {$exitCode}.",
                'inspect_stage1_diagnostics_and_resume',
                ['exitCode' => $exitCode],
            );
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
