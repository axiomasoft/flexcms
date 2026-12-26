<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Installation;

use CoreX\Context\Contracts\CurrentWorkScope;
use CoreX\Context\Contracts\WorkScopeRunner;
use FlexCMS\Delivery\Contracts\InstallationMarkerReader;
use FlexCMS\Delivery\Installation\Contracts\InstallStepContributor;
use FlexCMS\Delivery\Installation\InstallFailure;
use FlexCMS\Delivery\Installation\InstallPlan;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Context\SiteDataContext;
use FlexCMS\Sites\Installation\VerifiedInstall;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Commerz\StoreBinding;
use FlexStore\Storefront\Data\DemoRefs;
use Illuminate\Database\RecordsNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Store-only tail of the verified installation. Delivery owns the journal. */
final readonly class StorefrontInstallStep implements InstallStepContributor
{
    public function __construct(private SeedDemo $seed, private StoreBinding $binding) {}

    public function stepKey(): string
    {
        return 'storefront';
    }

    public function appliesTo(InstallPlan $plan): bool
    {
        return $plan->intent->receipt->profile === 'store';
    }

    public function isApplied(SiteScope $site): bool
    {
        return app(InstallationMarkerReader::class)->hasCompletedStep('storefront.v1');
    }

    public function verify(SiteScope $site): void
    {
        $this->binding->verify($this->binding->resolve($site));
    }

    public function run(SiteScope $site, VerifiedInstall $install, InstallPlan $plan): DemoRefs
    {
        return $this->handle($site, $install, $plan);
    }

    public function handle(SiteScope $site, VerifiedInstall $install, InstallPlan $plan): DemoRefs
    {
        $user = self::siteUser(Auth::guard()->user());
        InstallFailure::check($plan->installation === $site->installationId && $plan->intent->receipt->profile === 'store'
            && $install->account() === $site->accountId && $install->installationId === $site->installationId
            && app(SiteScope::class)->equals($site)
            && app(Viewer::class)->equals(Viewer::authenticated($site))
            && $user instanceof SiteUser && $user->principalId() === $install->subjectId
            && DB::transactionLevel() === 0, 'installer');
        $scope = app(SiteDataContext::class)->current();
        $markers = app(InstallationMarkerReader::class);

        return DB::transaction(fn ($db) => app(WorkScopeRunner::class)->run($scope, function () use ($db, $site, $install, $plan, $scope, $markers): DemoRefs {
            app(CurrentWorkScope::class)->assert($scope, $db);
            $this->binding->assertSite($site);
            $this->binding->assertTransaction();
            $markers->findInstallation($db, installationId: $site->installationId, lock: true)
                ?? throw new RecordsNotFoundException;
            $key = $site->key()->columns() + ['operation_id' => $plan->operation, 'step' => 'storefront.v1',
                'attempt' => 1, 'input_hash' => hash('sha256', $plan->digest.'/storefront.v1')];
            if ($markers->hasCompletedStep('storefront.v1')) {
                InstallFailure::check($markers->findStepByKey($db, $key) === 1, 'stale_step');
                $refs = $this->binding->resolve($site);
            } else {
                $refs = $this->seed->run($site, $install);
                $plan->boundary('effect.storefront');
                $this->binding->assertTransaction();
                $data = get_object_vars($refs);
                $markers->insertDoneStep($db, $key + ['stage' => 'done', 'result_refs' => CanonicalJson::encode($data),
                    'postcondition_digest' => CanonicalJson::digest($data), 'updated_at' => now()]);
            }
            $this->binding->verify($refs);
            $plan->assertLocks();

            return $refs;
        }));
    }

    private static function siteUser(?object $user): ?SiteUser
    {
        return $user instanceof SiteUser ? $user : null;
    }

    public function probeExpectation(): array
    {
        return [
            'path' => '/shop',
            'contains' => 'data-variant-id="v1"',
            'errorCode' => 'store_http',
        ];
    }
}
