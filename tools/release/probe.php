<?php
declare(strict_types=1);

use CoreX\Context\Contracts\TenantContextResolver;
use Illuminate\Contracts\Console\Kernel;
use Packman\Modules\Contracts\Definition\ModuleDiscovery;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Packman\Modules\Contracts\Lifecycle\{ModuleActivationGate, ModuleLifecycle};

require 'vendor/autoload.php';
try {
    $app = require 'bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $app->booted(function () use ($app, &$beforeConsole) {
        $beforeConsole = $app->getDeferredServices();
        ksort($beforeConsole);
    });
    $kernel->bootstrap();
    if (getenv('PROFILE') !== 'store' && $app['config']->has('storefront')) {
        throw new RuntimeException('foreign Store config cache');
    }
    if ($argc > 1) {
        $code = $kernel->call($argv[1]);
        echo $kernel->output();
        exit($code);
    }
    $gate = $app->make(ModuleActivationGate::class);
    $scope = $app->make(TenantContextResolver::class)->current();
    $decision = $gate->check($scope, 'axiomasoft/corex-media', 'standard');
    $discovered = $app->make(ModuleDiscovery::class)->discover();
    $compiled = $app->make(ModuleRegistry::class)->all();
    $sets = $app->make(Packman\Schema\Contracts\Migration\SchemaSets::class)->all();
    $plugins = Filament\Facades\Filament::getPanel('admin')->getPlugins();
    $loaded = array_keys($app->getLoadedProviders());
    sort($loaded);
    $deferred = $app->getDeferredServices();
    ksort($deferred);
    echo json_encode([
        'profile'=>getenv('PROFILE'), 'cached'=>$app->configurationIsCached(),
        'bootDeferred'=>$beforeConsole,
        'plugins'=>array_map(fn($plugin)=>$plugin::class, $plugins),
        'schema'=>array_map(fn($set)=>$set->id(), $sets),
        'loaded'=>$loaded, 'deferred'=>$deferred, 'registrations'=>$app->registrations,
        'discovery'=>array_column($discovered,'composerName'),
        'modules'=>array_column($compiled,'composerName'),
        'scope'=>$scope->id(), 'gate'=>$gate::class, 'allowed'=>$decision->allowed,
        'lifecycle'=>$app->make(ModuleLifecycle::class)::class,
        'routes'=>array_map(fn($route)=>$route->uri(), $app['router']->getRoutes()->getRoutes()),
    ], JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $e) {
    fwrite(STDERR, "$e\n");
    exit(1);
}
