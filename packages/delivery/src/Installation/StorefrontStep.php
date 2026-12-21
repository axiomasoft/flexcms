<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Installation;

use CoreX\Context\Contracts\{CurrentWorkScope, WorkScopeRunner};
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Sites\Installation\VerifiedInstall;
use FlexCMS\Sites\{SiteScope, Viewer};
use FlexStore\Storefront\Commerz\StoreBinding;
use FlexStore\Storefront\Data\DemoRefs;
use FlexStore\Storefront\Installation\SeedDemo;
use Illuminate\Support\Facades\DB;

/** Store-only tail of the verified installation. Delivery owns the journal. */
final readonly class StorefrontStep
{
    public function __construct(private SeedDemo $seed, private StoreBinding $binding) {}

    public function verify(SiteScope $site): void
    {
        $this->binding->verify($this->binding->resolve($site));
    }

    public function handle(SiteScope $site, VerifiedInstall $install, InstallPlan $plan): DemoRefs
    {
        InstallFailure::check($plan->installation === $site->installationId && $plan->intent->receipt->profile === 'store'
            && $install->account() === $site->accountId && $install->installationId === $site->installationId
            && app(SiteScope::class) == $site && app(Viewer::class) == Viewer::authenticated($site)
            && auth()->user()->principalId() === $install->subjectId && DB::transactionLevel() === 0, 'installer');
        $scope = app('sites.data');
        return DB::transaction(fn ($db) => app(WorkScopeRunner::class)->run($scope, function () use ($db, $site, $install, $plan, $scope) {
            app(CurrentWorkScope::class)->assert($scope, $db);
            $this->binding->assertSite($site);
            $this->binding->assertTransaction();
            $db->table('dlv_installations')->where('installation_id', $site->installationId)->lockForUpdate()->sole();
            $key = $site->key()->columns() + ['operation_id' => $plan->operation, 'step' => 'storefront.v1',
                'attempt' => 1, 'input_hash' => hash('sha256', $plan->digest.'/storefront.v1')];
            if ($db->table('dlv_steps')->where('step', 'storefront.v1')->exists()) {
                InstallFailure::check($db->table('dlv_steps')->where($key)->count() === 1, 'stale_step');
                $refs = $this->binding->resolve($site);
            } else {
                $refs = $this->seed->run($site, $install);
                $plan->boundary('effect.storefront');
                $this->binding->assertTransaction();
                $data = get_object_vars($refs);
                $db->table('dlv_steps')->insert($key + ['stage' => 'done', 'result_refs' => CanonicalJson::encode($data),
                    'postcondition_digest' => CanonicalJson::digest($data), 'updated_at' => now()]);
            }
            $this->binding->verify($refs);
            $plan->assertLocks();
            return $refs;
        }));
    }
}
