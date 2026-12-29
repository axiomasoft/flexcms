<?php

declare(strict_types=1);

namespace FlexCMS\Setup;

use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Contracts\WorkPrincipalAuthority;
use CoreX\Context\Laravel\WorkAuthentication;
use Filament\Facades\Filament;
use FlexCMS\Setup\Contracts\HomePublisher;
use FlexCMS\Setup\Contracts\SetupStepContributor;
use FlexCMS\Setup\InstallFailure as Guard;
use FlexCMS\Site\Models\Site;
use FlexCMS\Site\Models\SiteBinding;
use FlexCMS\Site\Models\StaffUser;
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
use FlexCMS\Trust\Verify\CanonicalJson as Json;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Packman\Modules\Data\Compiler\CompiledModule;

final readonly class RunInstall
{
    public function __construct(private RunStep $steps, private PlanInstall $schema, private InstallationMarker $marker,
        private ProvisionRoute $route, private CreateFirstAdmin $admin) {}

    /** @return array<string, mixed> */
    public function handle(InstallPlan $plan): array
    {
        $intent = $plan->intent;
        $plan->boundary('before.preflight');
        $boot = app(ProfileRuntimeContext::class);
        $modules = array_map(fn (CompiledModule $module): string => $module->composerName, app(ModuleRegistry::class)->all());
        Guard::check($modules === array_keys($boot->modules()) && $boot->profile() === $intent->receipt->profile && ($boot->writers()['sites'] ?? null) === SitesModule::owner()
            && ResolveSite::isStore() === ($intent->receipt->profile === 'store')
            && $boot->modules()[SitesModule::owner()] === SitesModule::class
            && $boot->permissions()[SitesModule::NODE] === SitesModule::RIGHTS
            && file_get_contents(base_path('bootstrap/registry.json')) === Json::encode($boot->modules()), 'profile_registry');
        app(ProbeInstall::class)->preflight($plan);
        $plan->boundary('after.preflight');
        $this->schema->apply($plan);
        $this->steps->handle($plan, Step::Marker, fn () => $this->marker->create($plan), fn (): array => $this->marker->verify($plan));
        $this->steps->handle($plan, Step::Route, fn () => $this->route->ensure($plan), fn (): array => $this->route->verify($plan));
        // A committed installation is read back as a normal site. Never issue installer authority again.
        $ready = isset($this->steps->history($plan)['ready']);
        $publication = $ready
            ? $this->provision($plan, null)
            : VerifiedInstall::run(fn (VerifiedInstall $install): array => $this->provision($plan, $install));
        $probes = app(ProbeInstall::class)->check($plan, $publication);
        $this->steps->handle($plan, Step::Ready, fn () => $this->marker->activate($plan),
            fn (): array => $this->marker->readiness($plan));

        return ['ok' => true, 'operationId' => $intent->state->operationId, 'stage1CommitToken' => $plan->digest,
            'postconditionDigest' => $intent->state->postconditionDigest, 'ready' => true, 'pending' => [], 'probes' => $probes];
    }

    /** @return array<string, mixed> */
    private function provision(InstallPlan $plan, ?VerifiedInstall $install): array
    {
        $intent = $plan->intent;
        $key = new SiteKey($plan->installation, $plan->site);
        $adminEmail = is_string($intent->config['adminEmail'] ?? null) ? $intent->config['adminEmail'] : '';
        $input = new FirstAdminInput($key, $adminEmail, $intent->password);
        $previous = app(WorkPrincipalAuthority::class);
        $subject = Host::id('subject', $plan->installation);
        if ($install instanceof VerifiedInstall) {
            Guard::check($install->subjectId === $subject, 'installer');
            app()->instance(WorkPrincipalAuthority::class, new InstallPrincipal($install));
        }
        try {
            $this->steps->handle($plan, Step::Site,
                function () use ($install, $plan, $intent): void {
                    Guard::check($install instanceof VerifiedInstall, 'installer');
                    app(CreateFirstSite::class)->handle($install, new SiteSeed($plan->site, $intent->receipt->domain));
                },
                function () use ($plan, $key): array {
                    $scope = app(ResolveSite::class)->handle(SiteInput::registered($key));
                    Guard::check($scope->accountId === $plan->account
                        && $scope->locale === 'ru' && $scope->version === 1
                        && (new Site)->newQuery()->getQuery()->count() === 1 && (new SiteBinding)->newQuery()->getQuery()->count() === 1
                        && (new SiteBinding)->newQuery()->getQuery()->where('host', $plan->intent->receipt->domain)->exists(), 'site_conflict');

                    return ['site' => $plan->site, 'domain' => $plan->intent->receipt->domain];
                });
            $this->steps->handle($plan, Step::Admin, function () use ($install, $input): void {
                Guard::check($install instanceof VerifiedInstall, 'installer');
                $this->admin->subject($install, $input);
            },
                function () use ($input, $subject): array {
                    $user = (new StaffUser)->newQuery()->getQuery()->where('id', $subject)
                        ->where('version', 1)->whereNull('revoked_at')->where('email', strtolower($input->login))->first();
                    Guard::check(is_object($user) && (new StaffUser)->newQuery()->getQuery()->count() === 1
                        && is_string($user->password ?? null)
                        && Hash::check($input->password, $user->password), 'admin_conflict');

                    return ['subject' => $user->id, 'version' => $user->version, 'credential' => hash('sha256', $user->password)];
                });
        } finally {
            app()->instance(WorkPrincipalAuthority::class, $previous);
        }

        $site = app(ResolveSite::class)->handle(SiteInput::registered($key));
        $user = app(SiteUserProvider::class)->member($site, $subject, 1);

        return app(WorkAuthentication::class)->run($user, function () use ($plan, $install, $user, $site): array {
            /** @var array<string, mixed> $result */
            $result = app(SiteExecution::class)->run($site, Viewer::authenticated($site), function () use ($plan, $install, $user): array {
                $this->steps->handle($plan, Step::Module, function () use ($install): void {
                    if (! DB::table('mod_modules')->exists()) {
                        Guard::check($install instanceof VerifiedInstall, 'installer');
                        $this->admin->activate($install);
                    }
                }, function (): array {
                    $tenant = app(TenantContextResolver::class)->current();
                    $module = DB::table('mod_modules')->first();
                    Guard::check(is_object($module) && $module->name === SitesModule::owner() && $module->edition === 'standard'
                        && DB::table('mod_modules')->count() === 1 && app(ModuleRegistry::class)->isActive($module->name, $tenant), 'module_inactive');

                    return ['id' => $module->id, 'module' => $module->name, 'version' => $module->version, 'state' => $module->state];
                });
                $this->steps->handle($plan, Step::Role, function () use ($install, $user): void {
                    Guard::check($install instanceof VerifiedInstall, 'installer');
                    $this->admin->assign($install, $user);
                }, function () use ($user): array {
                    $rights = CreateFirstAdmin::editorialRights();
                    $staff = StaffUser::query()->where('id', $user->principalId())->first();
                    $authUser = Auth::user();
                    Guard::check($staff instanceof StaffUser
                        && $staff->is_active
                        && $staff->revoked_at === null
                        && $authUser !== null && method_exists($authUser, 'canAccessPanel')
                        && (bool) $authUser->canAccessPanel(Filament::getPanel('admin')), 'role_unavailable');

                    return ['subject' => $staff->id, 'rights' => $rights];
                });
                $plan->boundary('before.seed');
                $site = $user->scope;
                foreach (app()->tagged(SetupStepContributor::class) as $contributor) {
                    if ($contributor instanceof SetupStepContributor && $contributor->appliesTo($plan)) {
                        if ($contributor->isApplied($site)) {
                            $contributor->verify($site);
                        } else {
                            Guard::check($install instanceof VerifiedInstall, 'installer');
                            $contributor->run($site, $install, $plan);
                            $plan->boundary('after.'.$contributor->stepKey());
                        }
                    }
                }
                $plan->boundary('after.seed');
                Guard::check((app(ProfileRuntimeContext::class)->release()['id'] ?? null) === $plan->intent->state->desiredRelease, 'release_composition');

                return app(HomePublisher::class)->handle($plan, $site, Viewer::authenticated($site));
            });

            return $result;
        });
    }
}
