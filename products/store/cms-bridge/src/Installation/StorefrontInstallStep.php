<?php

declare(strict_types=1);

namespace FlexStore\CmsBridge\Installation;

use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Setup\Contracts\SetupStepContributor;
use FlexCMS\Setup\InstallFailure;
use FlexCMS\Setup\InstallPlan;
use FlexCMS\Setup\VerifiedInstall;
use FlexCMS\System\Contracts\InstallationMarkerReader;
use FlexCMS\Trust\Verify\CanonicalJson;
use FlexStore\Core\Commerz\StoreBinding;
use FlexStore\Core\Data\DemoRefs;
use Illuminate\Database\RecordsNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Store-only tail of the verified installation. Setup/System own the journal. */
final readonly class StorefrontInstallStep implements SetupStepContributor
{
    public function __construct(private StoreBinding $binding) {}

    public function stepKey(): string
    {
        return 'storefront';
    }

    public function appliesTo(InstallPlan $plan): bool
    {
        return $plan->intent->receipt->profile === 'store';
    }

    public function isApplied(ExecutionContext $site): bool
    {
        return app(InstallationMarkerReader::class)->hasCompletedStep('storefront.v1');
    }

    public function verify(ExecutionContext $site): void
    {
        $this->binding->verify($this->binding->resolve($site));
    }

    public function run(ExecutionContext $site, VerifiedInstall $install, InstallPlan $plan): DemoRefs
    {
        return $this->handle($site, $install, $plan);
    }

    public function handle(ExecutionContext $site, VerifiedInstall $install, InstallPlan $plan): DemoRefs
    {
        $user = Auth::guard()->user();
        InstallFailure::check(
            $plan->installation === $site->installationId
            && $plan->intent->receipt->profile === 'store'
            && $install->account() === $site->tenantId
            && $install->installationId === $site->installationId
            && app(ExecutionContext::class)->equals($site)
            && $user instanceof Principal
            && $user->principalId() === $install->subjectId
            && DB::transactionLevel() === 0,
            'installer',
        );

        $markers = app(InstallationMarkerReader::class);

        return DB::transaction(function ($db) use ($site, $plan, $markers): DemoRefs {
            $this->binding->assertSite($site);
            $this->binding->assertTransaction();
            $markers->findInstallation($db, installationId: $site->installationId, lock: true)
                ?? throw new RecordsNotFoundException;

            $key = [
                'installation_id' => $site->installationId,
                'site_id' => $site->scope->scopeId,
                'operation_id' => $plan->operation,
                'step' => 'storefront.v1',
                'attempt' => 1,
                'input_hash' => hash('sha256', $plan->digest.'/storefront.v1'),
            ];

            if ($markers->hasCompletedStep('storefront.v1')) {
                InstallFailure::check($markers->findStepByKey($db, $key) === 1, 'stale_step');
                $refs = $this->binding->resolve($site);
            } else {
                $refs = $this->binding->resolve($site);
                $plan->boundary('effect.storefront');
                $this->binding->assertTransaction();
                $data = get_object_vars($refs);
                $markers->insertDoneStep($db, $key + [
                    'stage' => 'done',
                    'result_refs' => CanonicalJson::encode($data),
                    'postcondition_digest' => CanonicalJson::digest($data),
                    'updated_at' => now(),
                ]);
            }

            $this->binding->verify($refs);
            $plan->assertLocks();

            return $refs;
        });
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
