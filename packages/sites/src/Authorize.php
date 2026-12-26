<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

use CoreX\Access\Contracts\AccessChecker;
use CoreX\Data\Enums\FieldUse;
use FlexCMS\Sites\Fields\SiteFieldPolicy;
use FlexCMS\Sites\Queries\VisibleRecords;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use CoreX\Context\Contracts\TenantContextResolver;

final class Authorize
{
    /** C2 intent catalogue. Only operations with a bound owner are executable here. */
    public const array MATRIX = [
        'visitor' => ['pages.read_public', 'media.read_granted', 'offers.list', 'forms.submit'],
        'cart_owner' => ['checkout.confirm', 'receipt.read'],
        'editor' => ['panel.enter', 'pages.preview', 'pages.edit'],
        'publisher' => ['pages.publish'],
        'administrator' => ['panel.enter', 'extensions.install', 'extensions.disable', 'catalog.manage'],
        'operator' => ['orders.read'],
        'worker' => ['extensions.apply'],
        'studio' => [],
    ];

    public function handle(SiteScope $scope, Viewer $viewer, ActionRequest $request): Decision
    {
        $deny = new Decision(false, 'forbidden', [], 'sites.v1');
        $hidden = new Decision(false, 'hidden', [], 'sites.v1');
        if (!app()->bound(SiteScope::class) || app(SiteScope::class) != $scope || app(Viewer::class) != $viewer) {
            return $hidden;
        }
        app(ResolveSite::class)->assertCurrent($scope);
        if (!app(ModuleRegistry::class)->isActive(SitesModule::owner(), app(TenantContextResolver::class)->current())) {
            return $deny;
        }
        $allow = new Decision(true, 'allowed', $request->fields, 'sites.v1');
        if ($viewer->kind() === ViewerKind::Guest) {
            if ($request->resource === 'forms' && $request->action === 'submit'
                && $request->fields === [] && $request->record === null && auth()->guest()
                && app()->bound(\FlexCMS\Sites\Context\PublicAction::class)
                && app(\FlexCMS\Sites\Context\PublicAction::class) === \FlexCMS\Sites\Context\PublicAction::SubmitForm
                && app()->bound(\FlexCMS\Publication\Contracts\PublicBlockPresenter::class)) {
                return $allow;
            }
            return $request->resource === 'pages' && $request->action === 'read_public'
                && $request->fields === ['slug', 'title'] && $request->record === null && auth()->guest() ? $allow : $hidden;
        }
        if ($viewer->kind() === ViewerKind::Job && ($request->resource !== 'pages' || $request->action !== 'edit')) {
            return $deny;
        }
        if ($viewer != Viewer::authenticated($scope)) {
            return $deny;
        }
        $principal = auth()->user();
        $checker = app(AccessChecker::class);
        if ($request->resource === 'panel' && $request->action === 'enter' && $request->record === null && $request->fields === []) {
            return $checker->allowed($principal, SitesModule::NODE, 'panel') ? $allow : $deny;
        }
        if ($request->resource === 'catalog' && $request->action === 'manage' && $request->record === null && $request->fields === []) {
            if (!app()->bound(Capabilities\SiteCapabilities::class) || !app(Capabilities\SiteCapabilities::class)->has('commerce')) {
                return $deny;
            }
            if (DB::transactionLevel() > 0) {
                $key = $scope->key()->columns();
                DB::table('sit_sites')->where($key)->sharedLock()->first();
                DB::table('sit_users')->where($key)->where('subject_id', $principal->principalId())->sharedLock()->first();
                $subject = ['principal_type' => 'user', 'principal_id' => $principal->principalId()];
                $roles = DB::table('aut_role_assignments')->where($subject)->sharedLock()->pluck('role_id');
                DB::table('aut_role_matrix')->whereIn('role_id', $roles)->where('entity_key', SitesModule::NODE)
                    ->sharedLock()->get(['action']);
                DB::table('aut_direct_grants')->where($subject)->sharedLock()->get(['permission_key']);
            }
            return $checker->allowed($principal, SitesModule::NODE, 'panel')
                && $checker->allowed($principal, SitesModule::NODE, 'catalog') ? $allow : $deny;
        }
        if ($request->resource !== 'pages' || $request->fields !== ['title'] || !Str::isUuid($request->record)) {
            return $deny;
        }
        $action = match ($request->action) {
            'preview' => 'preview',
            'edit' => 'write',
            default => null,
        };
        if (!$action) {
            return $deny;
        }
        $node = $this->authorizedRecord($scope, $request->record, $action);
        if ($node instanceof Decision) {
            return $node;
        }
        $use = $action === 'write' ? FieldUse::Write : FieldUse::Read;
        return app(SiteFieldPolicy::class)->allow($scope, $viewer, $node, $use, $request->fields) ? $allow : $deny;
    }

    /** Technical identity registration does not edit a Sites page field. */
    public function registerPageConsumer(SiteScope $scope, Viewer $viewer, string $record): Decision
    {
        $panel = $this->handle($scope, $viewer, new ActionRequest('panel', 'enter', []));
        if (!$panel->allowed) {
            return $panel;
        }
        if (!Str::isUuid($record)) {
            return new Decision(false, 'forbidden', [], 'sites.v1');
        }
        $node = $this->authorizedRecord($scope, $record, 'write');
        return $node instanceof Decision ? $node : new Decision(true, 'allowed', [], 'sites.v1');
    }

    private function authorizedRecord(SiteScope $scope, string $record, string $action): Node|Decision
    {
        $principal = auth()->user();
        $checker = app(AccessChecker::class);
        if (!$checker->allowed($principal, SitesModule::NODE, $action)) {
            return new Decision(false, 'forbidden', [], 'sites.v1');
        }
        $node = app(VisibleRecords::class)->apply($scope, $principal, Node::query(), $action)
            ->select(['id', 'installation_id', 'site_id'])->find($record);
        if (!$node || !$checker->canOnRecord($principal, $action, $node)) {
            return new Decision(false, 'hidden', [], 'sites.v1');
        }
        return $node;
    }
}
