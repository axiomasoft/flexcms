<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Installation;

use CoreX\Context\Exceptions\ScopeAuthorityUnavailable;
use CoreX\Context\Exceptions\ScopeContextMismatch;
use CoreX\Context\Exceptions\ScopeStale;
use FlexCMS\Delivery\Bootstrap\BootstrapException;
use FlexCMS\Sites\Denied;
use Illuminate\Console\Command;

final class InstallCommand extends Command
{
    protected $signature = 'flexcms:install-stage1 {--operation-id=} {--config-ref=} {--state-dir=} {--tree-digest=} {--release-id=}';

    public function handle(InstallIntent $intent, PlanInstall $planner, RunInstall $runner): int
    {
        try {
            foreach (['operation-id' => 'OPERATION_ID', 'config-ref' => 'CONFIG_REF', 'state-dir' => 'PRIVATE_STATE_DIR',
                'tree-digest' => 'TREE_DIGEST', 'release-id' => 'RELEASE_ID'] as $option => $var) {
                InstallFailure::check($this->option($option) === getenv('FLEXCMS_'.$var), 'argument_mismatch');
            }
            $report = $runner->handle($planner->handle($intent));
        } catch (InstallFailure|Denied|BootstrapException|ScopeAuthorityUnavailable|ScopeContextMismatch|ScopeStale|\PDOException $e) {
            $this->line(json_encode(['ok' => false, 'class' => $e::class, 'error' => match (true) {
                $e instanceof InstallFailure, $e instanceof Denied => $e->getMessage(),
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
