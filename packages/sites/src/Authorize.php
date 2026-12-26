<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

use CoreX\Access\Contracts\AccessChecker;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Data\Enums\FieldUse;
use FlexCMS\Sites\Access\SiteAccessGuard;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Context\PublicAction;
use FlexCMS\Sites\Contracts\PublicFormSubmissionGate;
use FlexCMS\Sites\Fields\SiteFieldPolicy;
use FlexCMS\Sites\Queries\VisibleRecords;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Packman\Modules\Contracts\Registry\ModuleRegistry;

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
        if (! app()->bound(SiteScope::class) || ! app(SiteScope::class)->equals($scope) || ! app(Viewer::class)->equals($viewer)) {
            return $hidden;
        }
        app(ResolveSite::class)->assertCurrent($scope);
        if (! app(ModuleRegistry::class)->isActive(SitesModule::owner(), app(TenantContextResolver::class)->current())) {
            return $deny;
        }
        $allow = new Decision(true, 'allowed', $request->fields, 'sites.v1');
        if ($viewer->kind() === ViewerKind::Guest) {
            if ($request->resource === 'forms' && $request->action === 'submit'
                && $request->fields === [] && $request->record === null && auth()->guard()->guest()
                && app()->bound(PublicAction::class)
                && app(PublicAction::class) === PublicAction::SubmitForm
                && app()->bound(PublicFormSubmissionGate::class)
                && app(PublicFormSubmissionGate::class)->allowsSubmissions()) {
                return $allow;
            }

            return $request->resource === 'pages' && $request->action === 'read_public'
                && $request->fields === ['slug', 'title'] && $request->record === null && auth()->guard()->guest() ? $allow : $hidden;
        }
        if ($viewer->kind() === ViewerKind::Job && ($request->resource !== 'pages' || $request->action !== 'edit')) {
            return $deny;
        }
        if (! $viewer->equals(Viewer::authenticated($scope))) {
            return $deny;
        }
        $principal = SiteUser::fromGuard();
        if (! $principal instanceof SiteUser) {
            return $deny;
        }
        $checker = app(AccessChecker::class);
        if ($request->resource === 'panel' && $request->action === 'enter' && $request->record === null && $request->fields === []) {
            return $checker->allowed($principal, SitesModule::NODE, 'panel') ? $allow : $deny;
        }
        if ($request->resource === 'catalog' && $request->action === 'manage' && $request->record === null && $request->fields === []) {
            if (! app()->bound(Capabilities\SiteCapabilities::class) || ! app(Capabilities\SiteCapabilities::class)->has('commerce')) {
                return $deny;
            }
            if (DB::transactionLevel() > 0) {
                app(SiteAccessGuard::class)->lockForWrite($scope, $principal->principalId());
            }

            return $checker->allowed($principal, SitesModule::NODE, 'panel')
                && $checker->allowed($principal, SitesModule::NODE, 'catalog') ? $allow : $deny;
        }
        if ($request->resource !== 'pages' || $request->fields !== ['title'] || $request->record === null || ! Str::isUuid($request->record)) {
            return $deny;
        }
        $action = match ($request->action) {
            'preview' => 'preview',
            'edit' => 'write',
            default => null,
        };
        if ($action === null) {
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
        if (! $panel->allowed) {
            return $panel;
        }
        if (! Str::isUuid($record)) {
            return new Decision(false, 'forbidden', [], 'sites.v1');
        }
        $node = $this->authorizedRecord($scope, $record, 'write');

        return $node instanceof Decision ? $node : new Decision(true, 'allowed', [], 'sites.v1');
    }

    private function authorizedRecord(SiteScope $scope, string $record, string $action): Node|Decision
    {
        $principal = SiteUser::fromGuard();
        if (! $principal instanceof SiteUser) {
            return new Decision(false, 'forbidden', [], 'sites.v1');
        }
        $checker = app(AccessChecker::class);
        if (! $checker->allowed($principal, SitesModule::NODE, $action)) {
            return new Decision(false, 'forbidden', [], 'sites.v1');
        }
        $query = app(VisibleRecords::class)->apply($scope, $principal, Node::query(), $action);
        $query->getQuery()->select(['id', 'installation_id', 'site_id']);
        $node = $query->find($record);
        if (! $node instanceof Node || ! $checker->canOnRecord($principal, $action, $node)) {
            return new Decision(false, 'hidden', [], 'sites.v1');
        }

        return $node;
    }
}
