<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Tests;

use FlexCMS\Delivery\Bootstrap\Data\InstallLocation;
use FlexCMS\Delivery\Bootstrap\PrivateState;
use FlexCMS\Delivery\Installation\InstallIntent;
use FlexCMS\Delivery\Installation\InstallPlan;
use FlexCMS\Delivery\Installation\PlanInstall;
use FlexCMS\Delivery\Schema\DisposableDatabaseGuard;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\BeforeClass;
use PHPUnit\Runner\Filter\IncludeNameFilterIterator;
use PHPUnit\TextUI\Configuration\Registry;

require_once __DIR__.'/SeedInstallation.php';

trait HoldsSeedPlan
{
    private InstallPlan $seedPlan;

    // Stage 1 verifies the parent PID. Keep the lock in this process and let
    // its direct child run the original PHPUnit selection, including data sets.
    #[BeforeClass]
    public static function startSeedInstallation(): void
    {
        if (getenv('PROFILE') !== 'store' || getenv('FLEXCMS_PRIVATE_STATE_DIR') !== false) {
            return;
        }

        // A profile-only filter must still work without the T06 issuer.
        $config = Registry::get();
        if (defined(static::class.'::SEED_TESTS') && $config->hasFilter()) {
            $cases = array_map(static fn ($name) => new static($name), static::SEED_TESTS);
            $selected = new IncludeNameFilterIterator(new \RecursiveArrayIterator($cases), $config->filter());
            if (iterator_count($selected) === 0) {
                return;
            }
        }

        exit(SeedInstallation::runPhpUnit($_SERVER['argv']));
    }

    // Laravel runs this hook before the fixture adds its own schemas, sites and roles.
    protected function setUpHoldsSeedPlan(): void
    {
        if (getenv('PROFILE') !== 'store'
            || (defined(static::class.'::SEED_TESTS') && ! in_array($this->name(), static::SEED_TESTS, true))) {
            return;
        }
        $location = new InstallLocation(dirname(getenv('FLEXCMS_PRIVATE_STATE_DIR')));
        $tree = (new PrivateState)->load($location)->verifiedTreePath;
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
