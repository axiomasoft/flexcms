<?php

declare(strict_types=1);

namespace AzGuard\Laravel\Internal\Console\Commands;

use AzGuard\Changes\Internal\ChangePipeline;
use AzGuard\Kernel\Decision\StateToken;
use AzGuard\Laravel\Internal\Console\GrantCommandSupport;
use AzGuard\Panels\Internal\PanelResolver;
use Illuminate\Console\Command;
use Override;
use Packman\Attributes\Internal;

/**
 * Gives a panel state a new incarnation and version after a manual change of the tables or a restore of the database:
 * every token, cached decision and permission set of the old state stops passing the fence. Runs under the same lock
 * as every write of the panel, as the system actor `azguard:state:reset`. Production needs `--force`.
 */
#[Internal]
final class StateResetCommand extends Command
{
    use GrantCommandSupport;

    /** @var string */
    #[Override]
    protected $signature = 'azguard:state:reset
        {panel : The panel}
        {--force : Reset in production}';

    /** @var string */
    #[Override]
    protected $description = 'Start a new AzGuard state of a panel after a manual change or a restore';

    public function handle(ChangePipeline $pipeline, PanelResolver $resolver): int
    {
        return $this->attempt(function () use ($pipeline, $resolver): int {
            $panel = $resolver->select(panels: [$this->stringArgument('panel')]);
            $this->confirmIrreversible('Resetting the state of panel '.$panel->id(), $this->option('force') === true);
            $state = $this->asSystem(static fn (): StateToken => $pipeline->reset($panel));
            $this->components->info('Panel '.$panel->id().' has a new state: incarnation '.$state->incarnation().', version '.$state->version().'.');

            return self::SUCCESS;
        });
    }
}
