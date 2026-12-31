<?php

declare(strict_types=1);

namespace Flex\Setup;

use Filament\Facades\Filament;
use Flex\Access\Principal;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Foundation\Modules\Data\ModuleDescriptor;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use Flex\Identity\Models\StaffUser;
use Flex\Setup\Contracts\HomePublisher;
use Flex\Setup\Contracts\ProfileRuntimeContext;
use Flex\Setup\Contracts\SetupStepContributor;
use Flex\Setup\Contracts\SiteDirectoryPort;
use Flex\Setup\InstallFailure as Guard;
use Flex\Trust\Verify\CanonicalJson as Json;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Tenant\Enums\IsolationMode;

final readonly class RunInstall
{
    public function __construct(
        private RunStep $steps,
        private PlanInstall $schema,
        private InstallationMarker $marker,
        private ProvisionRoute $route,
    ) {}

    /** @return array<string, mixed> */
    public function handle(InstallPlan $plan): array
    {
        $intent = $plan->intent;
        $plan->boundary('before.preflight');
        $boot = app(ProfileRuntimeContext::class);
        $boot->assertConsistent();
        $modules = array_map(static fn (ModuleDescriptor $module): string => $module->name, app(ModuleDiscoverer::class)->discover());
        sort($modules, SORT_STRING);
        $sites = app(SiteDirectoryPort::class);
        $hasCommerce = $sites->hasCapability('commerce');
        Guard::check(
            $modules === array_keys($boot->modules())
            && $boot->profile() === $intent->receipt->profile
            && $hasCommerce === in_array($intent->receipt->profile, ['store', 'store-enterprise'], true)
            && ($boot->modules()[$sites->moduleName()] ?? null) === $sites->moduleClass()
            && file_get_contents(base_path('bootstrap/registry.json')) === Json::encode($boot->modules()),
            'profile_registry',
        );
        app(ProbeInstall::class)->preflight($plan);
        $plan->boundary('after.preflight');
        $this->schema->apply($plan);
        $this->steps->handle($plan, Step::Marker, fn () => $this->marker->create($plan), fn (): array => $this->marker->verify($plan));
        $this->steps->handle($plan, Step::Route, fn () => $this->route->ensure($plan), fn (): array => $this->route->verify($plan));
        $ready = isset($this->steps->history($plan)['ready']);
        $publication = $ready
            ? $this->provision($plan, null)
            : VerifiedInstall::run($plan->installation, fn (VerifiedInstall $install): array => $this->provision($plan, $install));
        $probes = app(ProbeInstall::class)->check($plan, $publication);
        $this->steps->handle($plan, Step::Ready, fn () => $this->marker->activate($plan), fn (): array => $this->marker->readiness($plan));

        return [
            'ok' => true,
            'operationId' => $intent->state->operationId,
            'stage1CommitToken' => $plan->digest,
            'postconditionDigest' => $intent->state->postconditionDigest,
            'ready' => true,
            'pending' => [],
            'probes' => $probes,
        ];
    }

    /** @return array<string, mixed> */
    private function provision(InstallPlan $plan, ?VerifiedInstall $install): array
    {
        $intent = $plan->intent;
        $adminEmail = strtolower(is_string($intent->config['adminEmail'] ?? null) ? $intent->config['adminEmail'] : '');
        $subject = Host::id('subject', $plan->installation);
        if ($install instanceof VerifiedInstall) {
            Guard::check($install->subjectId === $subject, 'installer');
        }

        $sites = app(SiteDirectoryPort::class);
        $this->steps->handle(
            $plan,
            Step::Site,
            function () use ($install, $plan, $intent, $sites): void {
                Guard::check($install instanceof VerifiedInstall, 'installer');
                $sites->ensureDefaultSite(
                    $plan->installation,
                    $plan->site,
                    Host::id('binding', $plan->installation),
                    $intent->receipt->domain,
                );
            },
            function () use ($plan, $sites): array {
                Guard::check($sites->verifyDefaultSite($plan->intent->receipt->domain), 'site_conflict');

                return ['site' => $plan->site, 'domain' => $plan->intent->receipt->domain];
            },
        );

        $this->steps->handle(
            $plan,
            Step::Admin,
            function () use ($install, $subject, $adminEmail, $intent): void {
                Guard::check($install instanceof VerifiedInstall, 'installer');
                StaffUser::query()->firstOrCreate(
                    ['id' => $subject],
                    [
                        'email' => $adminEmail,
                        'name' => 'Admin',
                        'password' => Hash::make($intent->password),
                        'version' => 1,
                        'is_active' => true,
                    ],
                );
            },
            function () use ($adminEmail, $subject, $intent): array {
                $user = StaffUser::query()->where('id', $subject)
                    ->where('version', 1)
                    ->where('email', $adminEmail)
                    ->where('revoked_at', null)
                    ->first();
                Guard::check(
                    $user instanceof StaffUser
                    && $user->revoked_at === null
                    && StaffUser::query()->getQuery()->count() === 1
                    && is_string($user->password)
                    && Hash::check($intent->password, $user->password),
                    'admin_conflict',
                );

                return ['subject' => $user->id, 'version' => $user->version, 'credential' => hash('sha256', $user->password)];
            },
        );

        $restoreEpoch = is_string($plan->intent->state->postconditionDigest) && preg_match('/^[0-9a-f]{64}$/', $plan->intent->state->postconditionDigest) === 1
            ? $plan->intent->state->postconditionDigest
            : hash('sha256', $plan->digest);

        $ctx = new ExecutionContext(
            installationId: $plan->installation,
            tenantId: $plan->account,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($plan->account, 'site', $plan->site),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: $restoreEpoch,
            appId: ExecutionContext::defaultAppIdForInstallation($plan->installation),
        );
        $principal = Principal::staff($subject, $plan->account);
        app(ContextStateHolder::class)->bind($ctx);

        $this->steps->handle(
            $plan,
            Step::Module,
            function () use ($install): void {
                if (! DB::table('mod_modules')->exists()) {
                    Guard::check($install instanceof VerifiedInstall, 'installer');
                }
            },
            function () use ($sites): array {
                $tenant = app(TenantContextResolver::class)->current();
                $module = DB::table('mod_modules')->first();
                Guard::check(
                    is_object($module)
                    && ($module->name ?? null) === $sites->moduleName()
                    && app(ModuleRegistry::class)->isActive($sites->moduleName(), $tenant),
                    'module_inactive',
                );

                return ['id' => $module->id, 'module' => $module->name, 'version' => $module->version, 'state' => $module->state];
            },
        );

        $this->steps->handle(
            $plan,
            Step::Role,
            function () use ($install): void {
                Guard::check($install instanceof VerifiedInstall, 'installer');
            },
            function () use ($subject): array {
                $staff = StaffUser::query()->where('id', $subject)->first();
                $authUser = Auth::user();
                Guard::check(
                    $staff instanceof StaffUser
                    && $staff->is_active
                    && $staff->revoked_at === null
                    && $authUser !== null
                    && method_exists($authUser, 'canAccessPanel')
                    && (bool) $authUser->canAccessPanel(Filament::getPanel('admin')),
                    'role_unavailable',
                );

                return ['subject' => $staff->id, 'rights' => ['site.read', 'site.manage']];
            },
        );

        $plan->boundary('before.seed');
        foreach (app()->tagged(SetupStepContributor::class) as $contributor) {
            if ($contributor instanceof SetupStepContributor && $contributor->appliesTo($plan)) {
                if ($contributor->isApplied($ctx)) {
                    $contributor->verify($ctx);
                } else {
                    Guard::check($install instanceof VerifiedInstall, 'installer');
                    $contributor->run($ctx, $install, $plan);
                    $plan->boundary('after.'.$contributor->stepKey());
                }
            }
        }
        $plan->boundary('after.seed');
        Guard::check((app(ProfileRuntimeContext::class)->release()['id'] ?? null) === $plan->intent->state->desiredRelease, 'release_composition');

        return app(HomePublisher::class)->handle($plan, $ctx, $principal);
    }
}
