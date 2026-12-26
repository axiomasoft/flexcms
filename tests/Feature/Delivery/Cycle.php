<?php

declare(strict_types=1);

use CoreX\Context\Contracts\PhysicalBindingVerifier;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Data\PhysicalBinding;
use CoreX\Context\Laravel\DatabaseScopeControl;
use FlexCMS\Delivery\Installation\Host;
use FlexCMS\Delivery\Schema\DisposableDatabaseGuard;
use FlexCMS\Sites\Installation\VerifiedInstall;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// Run the destructive epoch change on a physical copy of the observed databases.
require_once getcwd().'/vendor/autoload.php';
if (is_file(getcwd().'/bootstrap/local-autoload.php')) {
    require_once getcwd().'/bootstrap/local-autoload.php';
}
$dir = $argv[1];
$host = json_decode(file_get_contents($dir.'/private/host.json'), true);
$topology = json_decode(file_get_contents($dir.'/private/topology.json'), true);
$private = dirname($dir).'/drain';
if (! is_dir($private)) {
    mkdir($private, 0700);
}
foreach (['pgsql' => 'app', 'control' => 'control'] as $alias => $name) {
    $host['connections'][$alias]['database'] = $topology[$name.'Database'] = 't06_cycle_'.$name;
}
file_put_contents($private.'/topology.json', json_encode($topology));
putenv('SITES_INSTALLER_ID='.Host::id('subject', $topology['installation']));
$app = Host::application($private, $host, trim(file_get_contents($dir.'/shared/secrets/app.key')));
$app->make(Kernel::class)->bootstrap();
$guard = DisposableDatabaseGuard::fromEnvironment();
foreach ($host['connections'] as $alias => $connection) {
    $guard->assertDisposable(DB::connection($alias), $connection['database']);
}
$cycle = function (?VerifiedInstall $install) {
    $control = app(DatabaseScopeControl::class);
    $tenant = app(TenantContextResolver::class)->current();
    $account = $install?->account() ?? $tenant->id();
    $old = $control->resolve($tenant->account);
    $closing = $control->close($account, $old->controlRevision);
    $closed = $control->drain($account, $closing);
    $new = new PhysicalBinding($old->deploymentId, $old->bindingId, $old->bindingGeneration,
        $old->accountIncarnation, bin2hex(random_bytes(32)));
    $writer = DB::scalar('select pg_backend_pid()');
    $count = DB::table('dlv_installations')->where('restore_epoch', $old->restoreEpoch)->update(['restore_epoch' => $new->restoreEpoch]);
    DB::purge();
    $reader = DB::scalar('select pg_backend_pid()');
    $opened = $control->reopen($account, $closed, $new, function ($binding) use ($tenant) {
        app(PhysicalBindingVerifier::class)->verify($binding, $tenant, DB::connection());

        return true;
    });
    DB::purge('control');
    $actual = $control->resolve($tenant->account);
    echo json_encode([$closing, $closed, $opened, $actual->mode, $actual->restoreEpoch === $new->restoreEpoch, $count, $writer, $reader]);
};
if (DB::table('dlv_installations')->sole()->stage === 'ready') {
    $cycle(null);
} else {
    VerifiedInstall::run($cycle);
}
