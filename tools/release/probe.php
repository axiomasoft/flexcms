<?php
declare(strict_types=1);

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
    if ($argc > 1) {
        $code = $kernel->call($argv[1]);
        echo $kernel->output();
        exit($code);
    }
    $gate = $app->make(ModuleActivationGate::class);
    // Offline composition checks have no installed tenant. Never resolve a live site here.
    $scope = new CoreX\Context\Data\TenantContext(
        new CoreX\Context\Data\AccountRef('offline', 'offline', 'inactive', [], []), boxed: true
    );
    $decision = $gate->check($scope, 'axiomasoft/corex-media', 'standard');
    $discovered = $app->make(ModuleDiscovery::class)->discover();
    $compiled = $app->make(ModuleRegistry::class)->all();
    $sets = $app->make(Packman\Schema\Contracts\Migration\SchemaSets::class)->all();
    $plugins = Filament\Facades\Filament::getPanel('admin')->getPlugins();
    $loaded = array_keys($app->getLoadedProviders());
    sort($loaded);
    $configKeys = array_keys($app['config']->all());
    sort($configKeys);
    $deferred = $app->getDeferredServices();
    ksort($deferred);
    $plan = $app->make(App\Bridge\Boot\ProfileBootPlan::class);
    if ($plan->release !== []) {
        $registry = $app->make(FlexCMS\Render\Data\BlockRegistry::class);
        foreach (['core.text-media', 'studio.pickup-points', 'extension.notice'] as $block) {
            $registry->require($block);
        }
        $store = $plan->profile === 'store';
        if ($store !== isset($registry->blocks['store.offer-grid'])
            || $store !== interface_exists(Commerz\Sales\Checkout\Contracts\Checkout::class)
            || $store !== class_exists(FlexStore\Storefront\Queries\ListOffers::class)
            || !$app->make(FlexCMS\Publication\Contracts\SnapshotVerifier::class) instanceof App\Publication\StudioPoints
            || !$app->make(FlexCMS\MediaPublication\Contracts\ActiveGrantUses::class) instanceof App\Publication\ActiveImageUses) {
            throw new RuntimeException('release bindings');
        }
        $app->make(FlexCMS\Publication\PreparePublication::class);
        $app->make(FlexCMS\Publication\Publish::class);
        $app->make(FlexCMS\Publication\Queries\ReadPublishedPage::class);
    }
    echo json_encode([
        'profile'=>getenv('PROFILE'), 'cached'=>$app->configurationIsCached(),
        'configKeys'=>$configKeys,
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
} catch (RuntimeException $e) {
    fwrite(STDERR, "$e\n");
    exit(1);
}
