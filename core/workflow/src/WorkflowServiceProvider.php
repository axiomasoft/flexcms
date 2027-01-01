<?php

declare(strict_types=1);

namespace Flex\Workflow;

use Flex\Foundation\Context\Contracts\ProviderReceiptProjector;
use Flex\Foundation\Foundation\Contracts\ModuleReferences;
use Flex\Workflow\Approvals\ApprovalBatchRepository;
use Flex\Workflow\Approvals\Console\ExpireApprovalBatchesCommand;
use Flex\Workflow\Contracts\EngineAdapter;
use Flex\Workflow\Contracts\WorkflowBinding;
use Flex\Workflow\Execution\Internal\SqlWorkflowBinding;
use Flex\Workflow\Execution\Internal\UnavailableEngineAdapter;
use Flex\Workflow\Execution\Internal\WorkflowModuleReferences;
use Flex\Workflow\Execution\Internal\WorkflowReceiptProjector;
use Flex\Workflow\Execution\Laravel\Commands\SweepWorkflowIntents;
use Flex\Workflow\Internal\DangerousModesCheck;
use Flex\Workflow\Internal\WorkflowOptions;
use Flex\Workflow\Laravel\WorkflowBindingFactory;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Contracts\RuntimeConfigCheck;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class WorkflowServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->tag(WorkflowModuleReferences::class, ModuleReferences::class);

        $this->app->tag((new WorkflowModule)->schemaSetProviders(), SchemaSetProvider::class);

        $this->mergeConfigFrom(__DIR__.'/../config/corex-workflow.php', 'corex-workflow');
        $this->app->singleton(WorkflowOptions::class, static fn (Application $app): WorkflowOptions => WorkflowOptions::fromArray(
            (array) $app->make(Repository::class)->get('corex-workflow', []),
        ));
        $this->app->tag([DangerousModesCheck::class], RuntimeConfigCheck::class);
        $this->app->bindIf(EngineAdapter::class, UnavailableEngineAdapter::class);
        $this->app->scoped(SqlWorkflowBinding::class, static fn (Application $app): WorkflowBinding => (new WorkflowBindingFactory)->make($app));
        $this->app->alias(SqlWorkflowBinding::class, WorkflowBinding::class);
        $this->app->bindIf(ApprovalBatchRepository::class, static fn (Application $app): ApprovalBatchRepository => new ApprovalBatchRepository(
            connection: $app->make(DatabaseManager::class)->connection(),
        ));
        $this->app->tag(WorkflowReceiptProjector::class, ProviderReceiptProjector::class);
        $this->commands([
            SweepWorkflowIntents::class,
            ExpireApprovalBatchesCommand::class,
        ]);
    }

    public function boot(): void
    {
        $this->app->make(WorkflowOptions::class);

        if ($this->app->runningInConsole()) {
            $this->app->afterResolving(Schedule::class, static function (Schedule $schedule): void {
                $schedule->command('flex:approvals:expire')->everyFiveMinutes()->withoutOverlapping();
            });
        }
    }
}
