<?php

declare(strict_types=1);

namespace Flex\Setup;

use Closure;
use Flex\Access\Principal;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ExecutionContextTenantResolver;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Foundation\Modules\Discovery\ModuleInventory;
use Flex\Setup\Contracts\HomePublisher;
use Flex\Setup\Contracts\ProfileRuntimeContext;
use Flex\Setup\Contracts\SetupStepContributor;
use Flex\Setup\Contracts\SiteDirectoryPort;
use Flex\Setup\Data\PublishedHome;
use Flex\Setup\InstallFailure as Guard;
use Illuminate\Container\Attributes\Give;
use Illuminate\Container\Attributes\Tag;
use Tenant\Enums\IsolationMode;

final readonly class RunInstall
{
    /**
     * @param  Closure(): HomePublisher  $publishHome
     * @param  iterable<SetupStepContributor>  $contributors
     */
    public function __construct(
        private RunStep $steps,
        private PlanInstall $schema,
        private InstallationMarker $marker,
        private SyncRestoreEpoch $epochs,
        private ProvisionRoute $route,
        private InstallAdministrator $admin,
        private ProbeInstall $probe,
        private ProfileRuntimeContext $profile,
        private SiteDirectoryPort $sites,
        private ModuleInventory $inventory,
        private ContextStateHolder $holder,
        private ExecutionContextTenantResolver $tenants,
        #[Give(HomePublisher::FACTORY)] private Closure $publishHome,
        #[Tag(SetupStepContributor::class)] private iterable $contributors,
    ) {}

    /** @return array<string, mixed> */
    public function handle(InstallPlan $plan): array
    {
        $intent = $plan->intent;
        $plan->boundary('before.preflight');
        $this->profile->assertConsistent();
        $modules = [];
        foreach ($this->inventory->packages() as $package) {
            $modules[$package->name] = $package->class;
        }
        ksort($modules, SORT_STRING);
        Guard::check(
            $modules === $this->profile->modules()
            && $this->profile->profile() === $intent->receipt->profile
            && $this->sites->hasCapability('commerce') === in_array($intent->receipt->profile, ['store', 'store-enterprise'], true)
            && ($modules[$this->sites->moduleName()] ?? null) === $this->sites->moduleClass(),
            'profile_registry',
        );
        $this->probe->preflight($plan, $modules);
        $plan->boundary('after.preflight');
        $this->schema->apply($plan);
        $this->steps->handle($plan, Step::Marker, fn () => $this->marker->create($plan), fn (): array => $this->marker->verify($plan));
        $this->epochs->handle($plan->binding->restoreEpoch, $plan->intent->location->privateDir);
        $this->steps->handle($plan, Step::Route, fn () => $this->route->ensure($plan), fn (): array => $this->route->verify($plan));
        $ready = isset($this->steps->history($plan)['ready']);
        $previousContext = $this->holder->current();
        $account = new AccountRef($plan->account, 'boxed', 'active', [], []);
        try {
            $publication = $this->tenants->runUnscopedConsole(
                $account,
                fn (): PublishedHome => $ready
                    ? $this->provision($plan, null)
                    : VerifiedInstall::run($plan->installation, fn (VerifiedInstall $install): PublishedHome => $this->provision($plan, $install)),
            );
        } finally {
            $this->holder->restore($previousContext);
        }
        $probes = $this->probe->check($plan, $publication);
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

    private function provision(InstallPlan $plan, ?VerifiedInstall $install): PublishedHome
    {
        $intent = $plan->intent;
        $subject = Host::id('subject', $plan->installation);
        if ($install instanceof VerifiedInstall) {
            Guard::check($install->subjectId === $subject, 'installer');
        }

        $sites = $this->sites;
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
                    $plan->account,
                );
            },
            function () use ($plan, $sites): array {
                Guard::check($sites->verifyDefaultSite($plan->intent->receipt->domain), 'site_conflict');

                return ['site' => $plan->site, 'domain' => $plan->intent->receipt->domain];
            },
        );

        $this->admin->provision($plan, $install, $subject);

        $restoreEpoch = $plan->binding->restoreEpoch;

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
        $this->holder->bind($ctx);

        $this->steps->handle(
            $plan,
            Step::Module,
            static function (): void {},
            function () use ($sites): array {
                // Preflight verified the entire name-to-class map. The immutable
                // inventory remains valid across every resumed setup step.
                Guard::check(($this->profile->modules()[$sites->moduleName()] ?? null) === $sites->moduleClass(), 'module_inactive');

                return ['module' => $sites->moduleName(), 'class' => $sites->moduleClass(), 'active' => true];
            },
        );

        $this->admin->grant($plan, $install, $subject);

        $plan->boundary('before.seed');
        foreach ($this->contributors as $contributor) {
            if ($contributor->appliesTo($plan)) {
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
        Guard::check(($this->profile->release()['id'] ?? null) === $plan->intent->state->desiredRelease, 'release_composition');

        return ($this->publishHome)()->handle($plan, $ctx, $principal);
    }
}
