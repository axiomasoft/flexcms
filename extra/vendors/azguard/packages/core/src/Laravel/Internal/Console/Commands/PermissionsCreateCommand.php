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
 * Creates a dynamic permission in one tenant of a panel that declares `dynamicPermissions()`, through the change
 * pipeline as the system actor `azguard:permissions:create`.
 */
#[Internal]
final class PermissionsCreateCommand extends Command
{
    use GrantCommandSupport;

    /** @var string */
    #[Override]
    protected $signature = 'azguard:permissions:create
        {name : Name of the permission, or panel:name}
        {--panel= : The panel; otherwise the panel resolver decides}
        {--label= : The label}
        {--group= : The group}
        {--tenant= : type:id, required for a panel with tenants}';

    /** @var string */
    #[Override]
    protected $description = 'Create a dynamic AzGuard permission';

    public function handle(PanelResolver $resolver): int
    {
        return $this->attempt(function () use ($resolver): int {
            $name = $this->stringArgument('name');
            $panel = $this->panelFor(permissions: [$name]);
            $local = $resolver->pattern($panel, $name)->local();
            $access = $this->access($panel);
            $label = $this->stringOption('label');
            $group = $this->stringOption('group');

            return $this->reportChange('Creation of permission '.$local,
                $this->asSystem(static fn (): ChangeResult => $access->permissions()->create($local, $label, $group)));
        });
    }
}
