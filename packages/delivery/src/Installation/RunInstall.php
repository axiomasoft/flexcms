<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Installation;

use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Contracts\WorkPrincipalAuthority;
use CoreX\Context\Laravel\WorkAuthentication;
use Filament\Facades\Filament;
use FlexCMS\Delivery\Installation\Contracts\HomePublisher;
use FlexCMS\Delivery\Installation\Contracts\InstallStepContributor;
use FlexCMS\Delivery\Installation\InstallFailure as Guard;
use FlexCMS\Delivery\Trust\CanonicalJson as Json;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\Contracts\ProfileRuntimeContext;
use FlexCMS\Sites\Installation\CreateFirstAdmin;
use FlexCMS\Sites\Installation\CreateFirstSite;
use FlexCMS\Sites\Installation\FirstAdminInput;
use FlexCMS\Sites\Installation\InstallPrincipal;
use FlexCMS\Sites\Installation\SiteSeed;
use FlexCMS\Sites\Installation\VerifiedInstall;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteKey;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Packman\Modules\Contracts\Registry\ModuleRegistry;

final readonly class RunInstall
{
    public function __construct(private RunStep $steps, private PlanInstall $schema, private InstallationMarker $marker,
        private ProvisionRoute $route, private CreateFirstAdmin $admin) {}

    public function handle(InstallPlan $plan): array
    {
        $intent = $plan->intent;
        $plan->boundary('before.preflight');
        $boot = app(ProfileRuntimeContext::class);
        $modules = array_map(fn ($module) => $module->composerName, app(ModuleRegistry::class)->all());
        Guard::check($modules === array_keys($boot->modules()) && $boot->profile() === $intent->receipt->profile && ($boot->writers()['sites'] ?? null) === SitesModule::owner()
            && ResolveSite::isStore() === ($intent->receipt->profile === 'store')
            && $boot->modules()[SitesModule::owner()] === SitesModule::class
            && $boot->permissions()[SitesModule::NODE] === SitesModule::RIGHTS
            && file_get_contents(base_path('bootstrap/registry.json')) === Json::encode($boot->modules()), 'profile_registry');
        app(ProbeInstall::class)->preflight($plan);
        $plan->boundary('after.preflight');
        $this->schema->apply($plan);
        $this->steps->handle($plan, Step::Marker, fn () => $this->marker->create($plan), fn () => $this->marker->verify($plan));
        $this->steps->handle($plan, Step::Route, fn () => $this->route->ensure($plan), fn () => $this->route->verify($plan));
        // A committed installation is read back as a normal site. Never issue installer authority again.
        $ready = isset($this->steps->history($plan)['ready']);
        $publication = $ready
            ? $this->provision($plan, null)
            : VerifiedInstall::run(fn ($install) => $this->provision($plan, $install));
        $probes = app(ProbeInstall::class)->check($plan, $publication);
        $this->steps->handle($plan, Step::Ready, fn () => $this->marker->activate($plan),
            fn () => $this->marker->readiness($plan));

        return ['ok' => true, 'operationId' => $intent->state->operationId, 'stage1CommitToken' => $plan->digest,
            'postconditionDigest' => $intent->state->postconditionDigest, 'ready' => true, 'pending' => [], 'probes' => $probes];
    }

    private function provision(InstallPlan $plan, ?VerifiedInstall $install): array
    {
        $intent = $plan->intent;
        $key = new SiteKey($plan->installation, $plan->site);
        $input = new FirstAdminInput($key, $intent->config['adminEmail'], $intent->password);
        $previous = app(WorkPrincipalAuthority::class);
        $subject = Host::id('subject', $plan->installation);
        if ($install !== null) {
            Guard::check($install->subjectId === $subject, 'installer');
            app()->instance(WorkPrincipalAuthority::class, new InstallPrincipal($install));
        }
        try {
            $this->steps->handle($plan, Step::Site,
                fn () => app(CreateFirstSite::class)->handle($install, new SiteSeed($plan->site, $intent->receipt->domain)),
                function () use ($plan, $key) {
                    $scope = app(ResolveSite::class)->handle(SiteInput::registered($key));
                    Guard::check($scope->accountId === $plan->account && $scope->workspaceId === null
                        && $scope->locale === 'ru' && $scope->version === 1
                        && DB::table('sit_sites')->count() === 1 && DB::table('sit_domains')->count() === 1
                        && DB::table('sit_domains')->where('host', $plan->intent->receipt->domain)->exists(), 'site_conflict');

                    return ['site' => $plan->site, 'domain' => $plan->intent->receipt->domain];
                });
            $this->steps->handle($plan, Step::Admin, fn () => $this->admin->subject($install, $input),
                function () use ($key, $input, $subject) {
                    $user = DB::table('sit_users')->where($key->columns())->where('subject_id', $subject)
                        ->where('version', 1)->whereNull('revoked_at')->where('login_key', $input->login)->first();
                    Guard::check($user && DB::table('sit_users')->count() === 1
                        && Hash::check($input->password, $user->password_hash), 'admin_conflict');

                    return ['subject' => $user->subject_id, 'version' => $user->version, 'credential' => hash('sha256', $user->password_hash)];
                });
        } finally {
            app()->instance(WorkPrincipalAuthority::class, $previous);
        }

        $site = app(ResolveSite::class)->handle(SiteInput::registered($key));
        $user = app(SiteUserProvider::class)->member($site, $subject, 1);

        return app(WorkAuthentication::class)->run($user, fn () => app(SiteExecution::class)->run($site, Viewer::authenticated($site), function () use ($plan, $install, $user) {
            $this->steps->handle($plan, Step::Module, function () use ($install) {
                if (! DB::table('mod_modules')->exists()) {
                    $this->admin->activate($install);
                }
            }, function () {
                $tenant = app(TenantContextResolver::class)->current();
                $module = DB::table('mod_modules')->first();
                Guard::check($module && $module->name === SitesModule::owner() && $module->edition === 'standard'
                    && DB::table('mod_modules')->count() === 1 && app(ModuleRegistry::class)->isActive($module->name, $tenant), 'module_inactive');

                return ['id' => $module->id, 'module' => $module->name, 'version' => $module->version, 'state' => $module->state];
            });
            $this->steps->handle($plan, Step::Role, fn () => $this->admin->assign($install, $user), function () use ($user) {
                $rights = CreateFirstAdmin::editorialRights();
                $assignment = DB::table('aut_role_assignments')->where('principal_type', 'user')
                    ->where('principal_id', $user->principalId())->whereNull('workspace_id')->whereNull('expires_at')->first();
                Guard::check($assignment && DB::table('aut_role_assignments')->count() === 1
                    && DB::table('aut_roles')->count() === 1 && DB::table('aut_roles')->where('id', $assignment->role_id)
                        ->where('slug', 'administrator')->whereNull('deleted_at')->exists()
                    && DB::table('aut_role_matrix')->count() === count($rights)
                    && CreateFirstAdmin::matchesRights($assignment->role_id, $rights)
                    && auth()->user()->canAccessPanel(Filament::getPanel('admin')), 'role_unavailable');

                return ['role' => $assignment->role_id, 'assignment' => $assignment->id, 'rights' => $rights];
            });
            $plan->boundary('before.seed');
            $site = $user->scope;
            foreach (app()->tagged(InstallStepContributor::class) as $contributor) {
                if ($contributor instanceof InstallStepContributor && $contributor->appliesTo($plan)) {
                    if ($contributor->isApplied($site)) {
                        $contributor->verify($site);
                    } else {
                        $contributor->run($site, $install, $plan);
                        $plan->boundary('after.'.$contributor->stepKey());
                    }
                }
            }
            $plan->boundary('after.seed');
            Guard::check((app(ProfileRuntimeContext::class)->release()['id'] ?? null) === $plan->intent->state->desiredRelease, 'release_composition');

            return app(HomePublisher::class)->handle($plan, $site, Viewer::authenticated($site));
        })
        );
    }
}
