<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Tests;

use FlexCMS\Delivery\Installation\{InstallIntent, InstallPlan, PlanInstall};
use FlexCMS\Delivery\Schema\DisposableDatabaseGuard;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__, 3).'/packages/delivery/src/Installation/load.php';

trait HoldsSeedPlan
{
    private InstallPlan $seedPlan;

    // Laravel runs this hook before the fixture adds its own schemas, sites and roles.
    protected function setUpHoldsSeedPlan(): void
    {
        $tree = getenv('T22_TREE');
        if ($tree === false) {
            return; // Profile-only tests do not run the installation fixture.
        }
        $cwd = getcwd();
        try {
            chdir($tree);
            $intent = InstallIntent::read($tree);
        } finally {
            chdir($cwd);
        }
        self::assertSame(getenv('PROFILE_PLAN_SHA256'), $intent->planHash);
        foreach (PlanInstall::CONNECTIONS as $alias => $name) {
            $db = DB::connection($alias);
            DisposableDatabaseGuard::fromEnvironment()->resetPublicSchema($db, $intent->config[$name.'Db']['database']);
            $db->statement('grant usage on schema public to site_runtime');
        }
        $planner = app(PlanInstall::class);
        $this->beforeApplicationDestroyed(fn () => $planner->release());
        $this->seedPlan = $planner->handle($intent);
    }
}
