<?php

declare(strict_types=1);

namespace AzGuard\Laravel\Internal\Console\Commands;

use AzGuard\Changes\ChangeResult;
use AzGuard\Laravel\Internal\Console\GrantCommandSupport;
use Illuminate\Console\Command;
use Override;
use Packman\Attributes\Internal;

/**
 * Revokes the stored grants of a permission or pattern of a subject in one scope and origin through the change
 * pipeline, as the system actor `azguard:permissions:revoke`.
 */
#[Internal]
final class PermissionsRevokeCommand extends Command
{
    use GrantCommandSupport;

    /** @var string */
    #[Override]
    protected $signature = 'azguard:permissions:revoke
        {subject : type:id, or the id when there is one subject model}
        {permission : Name, name with the panel prefix, panel:name or a pattern}
        {--panel= : The panel; otherwise the panel resolver decides}
        {--on= : type:id of the assignment scope; tenant-wide without it}
        {--tenant= : type:id, required for a panel with tenants}
        {--origin= : The origin of the grants (manual by default)}';

    /** @var string */
    #[Override]
    protected $description = 'Revoke an AzGuard permission from a subject';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            $subject = $this->subjectRef($this->stringArgument('subject'));
            $permission = $this->stringArgument('permission');
            $panel = $this->panelFor($subject, [$permission]);
            $access = $this->access($panel, $this->originOption())->for($subject);
            $context = $this->contextOption();

            return $this->reportChange('Revocation of permission '.$permission.' from '.$subject->key(),
                $this->asSystem(static fn (): ChangeResult => $access->revokePermission($permission, $context)));
        });
    }
}
