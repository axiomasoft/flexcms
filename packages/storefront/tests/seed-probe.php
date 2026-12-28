<?php

declare(strict_types=1);

use FlexCMS\Delivery\Installation\Host;
use FlexCMS\Delivery\Installation\InstallFailure;
use FlexCMS\Delivery\Installation\InstallIntent;
use FlexCMS\Delivery\Installation\PlanInstall;
use FlexCMS\Delivery\Installation\RunInstall;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

if (is_file(getcwd().'/bootstrap/local-autoload.php')) {
    require_once getcwd().'/bootstrap/local-autoload.php';
}
$intent = InstallIntent::read(getcwd());
require_once getcwd().'/vendor/autoload.php';
$app = Host::boot($intent);
$app->instance(InstallIntent::class, $intent);
$app->make(Kernel::class)->bootstrap();
$planner = app(PlanInstall::class);
$mode = $argv[1];
$trace = ['writes' => [], 'events' => []];
try {
    $plan = $planner->handle($intent);
    $trace['operation'] = $plan->operation;
    $trace['input'] = hash('sha256', $plan->digest.'/storefront.v1');
    $sql = 'select pg_backend_pid() as pid, pg_current_xact_id()::text as xid';
    DB::listen(static function (QueryExecuted $event) use (&$trace, $mode, $sql) {
        if (! preg_match('/^insert into "(cmz_stock_movements|dlv_steps)"/i', $event->sql, $match)
            || ($match[1] === 'dlv_steps' && ! in_array('storefront.v1', $event->bindings, true))) {
            return;
        }
        $trace['writes'][$match[1]] = $event->connection->selectOne($sql);
        if ($match[1] === 'cmz_stock_movements' && $mode === 'lose') {
            // Drop just the control xact lock, then restore the transaction depth without reacquiring it.
            $control = DB::connection('runtime_control');
            $control->rollBack();
            $control->beginTransaction();
        }
    });
    app('events')->listen('installation.boundary', static function (string $point) use (&$trace, $mode, $sql) {
        if (! in_array($point, ['before.seed', 'effect.storefront', 'after.seed'], true)) {
            return;
        }
        $trace['events'][] = $point;
        if ($point === 'after.seed') {
            // The rest of the installer (switch and readiness probes) belongs to T28.
            throw new InstallFailure('seed_complete');
        }
        if ($point === 'effect.storefront') {
            $trace['boundary'] = DB::selectOne($sql);
            $outside = DB::build(['name' => 'observer'] + DB::connection()->getConfig());
            $trace['observer'] = $outside->scalar('select pg_backend_pid()');
            foreach (['inside' => DB::connection(), 'outside' => $outside] as $name => $db) {
                $trace[$name] = [$db->table('cmz_stock_movements')->where('kind', 'receipt')->count(),
                    $db->table('dlv_steps')->where('step', 'storefront.v1')->count()];
            }
            if ($mode === 'interrupt') {
                throw new InstallFailure('after_receipt');
            }
        }
    });
    app(RunInstall::class)->handle($plan);
} catch (InstallFailure $failure) {
    $trace['stop'] = $failure->getMessage();
} finally {
    $planner->release();
}
echo json_encode($trace, JSON_THROW_ON_ERROR);
