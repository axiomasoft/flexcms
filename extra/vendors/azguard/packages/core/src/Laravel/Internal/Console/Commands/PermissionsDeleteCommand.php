<?php

declare(strict_types=1);

namespace AzGuard\Laravel\Internal\Console\Commands;

use AzGuard\Changes\ChangeResult;
use AzGuard\Laravel\Internal\Console\GrantCommandSupport;
use AzGuard\Panels\Internal\PanelResolver;
use Illuminate\Console\Command;
use Override;
use Packman\Attributes\Internal;

/**
 * Deletes a dynamic permission of one tenant with every stored grant of exactly that name, in one mutation of the
 * change pipeline as the system actor `azguard:permissions:delete`. Irreversible: production needs `--force`.
 */
#[Internal]
final class PermissionsDeleteCommand extends Command
{
    use GrantCommandSupport;

    /** @var string */
    #[Override]
    protected $signature = 'azguard:permissions:delete
        {name : Name of the permission, or panel:name}
        {--panel= : The panel; otherwise the panel resolver decides}
        {--tenant= : type:id, required for a panel with tenants}
        {--force : Delete in production}';

    /** @var string */
    #[Override]
    protected $description = 'Delete a dynamic AzGuard permission and its grants';

    public function handle(PanelResolver $resolver): int
    {
        return $this->attempt(function () use ($resolver): int {
            $name = $this->stringArgument('name');
            $panel = $this->panelFor(permissions: [$name]);
            $local = $resolver->pattern($panel, $name)->local();
            $access = $this->access($panel);
            $this->confirmIrreversible('Deleting permission '.$local.' and its grants', $this->option('force') === true);

            return $this->reportChange('Deletion of permission '.$local,
                $this->asSystem(static fn (): ChangeResult => $access->permissions()->delete($local)));
        });
    }
}
