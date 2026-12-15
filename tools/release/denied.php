<?php
declare(strict_types=1);

use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Data\PhysicalBinding;
use CoreX\Context\Laravel\{DatabaseScopeControl, ScopeControlSchema};
use Illuminate\Support\Facades\DB;
use Packman\Modules\Contracts\Lifecycle\ModuleLifecycle;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->afterBootstrapping(Illuminate\Foundation\Bootstrap\LoadConfiguration::class, function ($app) {
    $app->instance(CoreX\Context\Contracts\ControlStoreIsolation::class, new class implements CoreX\Context\Contracts\ControlStoreIsolation {
        public function verify(Illuminate\Database\ConnectionInterface $control, string $deploymentId): void
        {
            $sql = 'select system_identifier from pg_control_system()';
            if ($deploymentId !== 't01-cms' || $control->selectOne('select current_database() as db')->db !== 't01_control'
                || $control->selectOne($sql)->system_identifier === DB::selectOne($sql)->system_identifier) {
                throw new RuntimeException('unexpected control topology');
            }
        }
    });
    $app['config']->set('corex.scope.deployment_id', 't01-cms');
    $app['config']->set('corex.scope.control_connection', 'control');
    $app['config']->set('database.connections.control',
        ['database'=>'t01_control','host'=>'t01-control','url'=>null] + $app['config']->get('database.connections.pgsql'));
});
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('testing') || DB::connection()->getDatabaseName() !== 'cms'
    || DB::connection()->getConfig('host') !== 't01-cms') {
    throw new RuntimeException('isolated CMS required');
}
$connection = DB::connection('control');
$authority = $app->make(DatabaseScopeControl::class);
$ctx = $app->make(TenantContextResolver::class)->current();
$binding = new PhysicalBinding('t01-cms','cms-a',1,'incarnation-'.$ctx->id(),str_repeat('a',64));
if (!$connection->getSchemaBuilder()->hasTable('corex_scope_routes')) {
    ScopeControlSchema::install($connection);
}
if (!$connection->table('corex_scope_routes')->exists()) {
    $authority->register($ctx->id(), $binding);
}
if ($binding != $authority->resolve($ctx->account)) {
    throw new RuntimeException('unexpected scope');
}
echo 'control=', $connection->getDatabaseName(), ' account=', $ctx->id(), ' binding=', $binding->bindingId, "\n";
$lifecycle = $app->make(ModuleLifecycle::class);
echo $lifecycle::class, "\n";
for ($i=0; $i<2; ++$i) {
    $count = DB::table('mod_modules')->count();
    try {
        $lifecycle->enable('axiomasoft/corex-media');
        throw new RuntimeException('unexpected enable');
    } catch (CoreX\Context\Exceptions\ScopeAuthorityUnavailable $e) {
        echo $e::class, ' ', $e->getMessage(), "\n";
        $after = DB::table('mod_modules')->count();
        echo "rows $count -> $after\n";
        if ($count !== 0 || $after !== 0) {
            throw $e;
        }
    }
}
