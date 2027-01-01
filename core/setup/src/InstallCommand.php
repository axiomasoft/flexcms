<?php

declare(strict_types=1);

namespace Flex\Setup;

use Flex\Bootstrapper\BootstrapException;
use Flex\Foundation\Context\Exceptions\ScopeAuthorityUnavailable;
use Flex\Foundation\Context\Exceptions\ScopeContextMismatch;
use Flex\Foundation\Context\Exceptions\ScopeStale;
use Illuminate\Console\Command;

final class InstallCommand extends Command
{
    #[\Override]
    protected $signature = 'flexcms:install-stage1 {--operation-id=} {--config-ref=} {--state-dir=} {--tree-digest=} {--release-id=}';

    public function handle(InstallIntent $intent, PlanInstall $planner, RunInstall $runner): int
    {
        try {
            foreach (['operation-id' => 'OPERATION_ID', 'config-ref' => 'CONFIG_REF', 'state-dir' => 'PRIVATE_STATE_DIR',
                'tree-digest' => 'TREE_DIGEST', 'release-id' => 'RELEASE_ID'] as $option => $var) {
                InstallFailure::check($this->option($option) === getenv('FLEXCMS_'.$var), 'argument_mismatch');
            }
            $report = $runner->handle($planner->handle($intent));
        } catch (InstallFailure|BootstrapException|ScopeAuthorityUnavailable|ScopeContextMismatch|ScopeStale|\PDOException $e) {
            $this->line(json_encode(['ok' => false, 'class' => $e::class, 'error' => match (true) {
                $e instanceof InstallFailure => $e->getMessage(),
                $e instanceof BootstrapException => $e->errorCode,
                $e instanceof \PDOException => 'database_unavailable',
                default => 'binding_conflict',
            }], JSON_THROW_ON_ERROR));

            return self::FAILURE;
        } finally {
            $planner->release();
        }
        $this->line(json_encode($report, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
