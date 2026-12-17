<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Tests;

use FlexCMS\Delivery\Installation\StorefrontStep;
use FlexCMS\Sites\Installation\VerifiedInstall;
use FlexStore\Storefront\Data\DemoRefs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/HoldsSeedPlan.php';

trait SeedsStorefront
{
    use HoldsSeedPlan;

    protected function installDemo(): DemoRefs
    {
        self::assertTrue(isset($this->seedPlan), 'Run the fixture through packages/storefront/tests/with-seed-plan.php');
        app()->instance('request', Request::create('https://a.test/'));
        DB::table('dlv_installations')->update(['stage' => 'installing']);
        try {
            return VerifiedInstall::run(fn ($install) => $this->asAdminA(fn () =>
                app(StorefrontStep::class)->handle($this->siteA, $install, $this->seedPlan)));
        } finally {
            DB::table('dlv_installations')->update(['stage' => 'ready']);
            auth()->forgetGuards();
            $this->assertCleanScopeTickets();
        }
    }
}
