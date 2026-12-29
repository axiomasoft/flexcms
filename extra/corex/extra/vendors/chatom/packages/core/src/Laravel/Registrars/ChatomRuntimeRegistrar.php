<?php

declare(strict_types=1);

namespace Chatom\Laravel\Registrars;

use Chatom\Configuration\Internal\Console\ClearDefinitionsCommand;
use Chatom\Configuration\Internal\Console\OptimizeDefinitionsCommand;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Diagnostics\Internal\Console\ChatomAboutCommand;
use Chatom\Diagnostics\Internal\Console\DoctorCommand;
use Chatom\Diagnostics\Internal\Services\AboutReport;
use Chatom\Documents\Internal\Console\UpgradeNodesCommand;
use Chatom\Http\Internal\Rendering\ChatomExceptionRenderer;
use Chatom\Internal\Console\InstallCommand;
use Chatom\Internal\Console\PruneCommand;
use Chatom\Operations\Internal\Console\PipelinesCommand;
use Chatom\Outbox\Internal\Console\OutboxCommand;
use Chatom\Outbox\Internal\Console\RelayCommand;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Repair\Internal\Console\RepairCommand;
use Chatom\Repair\Internal\Console\RestoreRehearseCommand;
use Chatom\Schema\Internal\Console\SchemaDoctorCommand;
use Chatom\Schema\Internal\Console\SchemaRepairCommand;
use Chatom\Schema\Internal\Console\SchemaStatusCommand;
use Chatom\Schema\Internal\Console\SchemaSyncCommand;
use Chatom\Schema\Internal\Console\SchemaUninstallCommand;
use Chatom\Spaces\Internal\Console\MakeSpaceCommand;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Console\AboutCommand;
use Packman\Attributes\Internal;
use Packman\Foundation\Contracts\PackageRegistrar;

/** Boots compiled Chatom runtime definitions, exception rendering, and console metadata. */
#[Internal('Package registrar invoked by ChatomServiceProvider.')]
final class ChatomRuntimeRegistrar implements PackageRegistrar
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        // Definitions are resolved here, not during register().
        $app->make(RuntimeDefinitions::class);
        ChatomExceptionRenderer::register($app);

        if ($app->runningInConsole()) {
            AboutCommand::add('Chatom', static fn (): array => $app->make(AboutReport::class)->summary());
        }
    }

    /** @return list<class-string|object> */
    public static function consoleCommands(Application $app): array
    {
        return [
            OptimizeDefinitionsCommand::class,
            ClearDefinitionsCommand::class,
            PipelinesCommand::class,
            ...$app->make(PluginContributions::class)->commands(),
            InstallCommand::class,
            SchemaSyncCommand::class,
            SchemaStatusCommand::class,
            SchemaDoctorCommand::class,
            SchemaRepairCommand::class,
            SchemaUninstallCommand::class,
            UpgradeNodesCommand::class,
            MakeSpaceCommand::class,
            PruneCommand::class,
            DoctorCommand::class,
            ChatomAboutCommand::class,
            RepairCommand::class,
            RestoreRehearseCommand::class,
            RelayCommand::class,
            OutboxCommand::class,
        ];
    }
}
