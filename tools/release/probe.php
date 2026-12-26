<?php

declare(strict_types=1);

use App\Bridge\Boot\ProfileBootPlan;
use App\Publication\ActiveImageUses;
use App\Publication\StudioPoints;
use Commerz\Sales\Checkout\Contracts\Checkout;
use CoreX\Context\Data\AccountRef;
use CoreX\Context\Data\TenantContext;
use FlexCMS\MediaPublication\Contracts\ActiveGrantUses;
use FlexCMS\Publication\Contracts\SnapshotVerifier;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\Publish;
use FlexCMS\Publication\Queries\ReadPublishedPage;
use FlexCMS\Render\Data\BlockRegistry;
use FlexStore\Storefront\Queries\ListOffers;
use Illuminate\Contracts\Console\Kernel;
use Packman\Modules\Contracts\Definition\ModuleDiscovery;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Contracts\Lifecycle\ModuleLifecycle;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Symfony\Component\Yaml\Yaml;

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
    $scope = new TenantContext(
        new AccountRef('offline', 'offline', 'inactive', [], []), boxed: true
    );
    $decision = $gate->check($scope, 'axiomasoft/corex-media', 'standard');
    $discovered = $app->make(ModuleDiscovery::class)->discover();
    $compiled = $app->make(ModuleRegistry::class)->all();
    $sets = $app->make(SchemaSets::class)->all();
    $plugins = Filament\Facades\Filament::getPanel('admin')->getPlugins();
    $loaded = array_keys($app->getLoadedProviders());
    sort($loaded);
    $configKeys = array_keys($app['config']->all());
    sort($configKeys);
    $deferred = $app->getDeferredServices();
    ksort($deferred);
    $plan = $app->make(ProfileBootPlan::class);
    if ($plan->release !== [] || getenv('T43_LOCAL_ONLY') === '1') {
        // Inspect the effective configuration on both cold and cached boots. Never log secrets.
        $config = $app['config'];
        $mailer = $config->get('mail.default');
        if (! $app->environment('testing') || ! in_array($mailer, ['log', 'array'], true)
            || $config->get("mail.mailers.$mailer.transport") !== $mailer
            || $config->get('app.url') !== 'http://localhost'
            || $config->get('logging.channels.slack.url') || $config->get('services.slack.notifications.channel')
            || $config->get('mail.mailers.smtp.url') || $config->get('mail.mailers.smtp.host') !== '127.0.0.1'
            || class_exists(Yaml::class) !== ($plan->profile === 'studio')) {
            throw new RuntimeException('local test profile required');
        }
        if ($plan->profile === 'store') {
            $receiver = $config->get('storefront.receiver');
            if ($config->get('storefront.testMode') !== true || $config->get('storefront.pickup.provider') !== 'local'
                || $config->get('commerz-sales.orders.payment_due_minutes') !== null
                || ($receiver['testMode'] ?? null) !== true || ($receiver['enabled'] ?? null) !== false
                || ($receiver['baseUrl'] ?? null) !== '' || ($receiver['sendSecret'] ?? null) !== ''
                || ($receiver['replySecret'] ?? null) !== '') {
                throw new RuntimeException('local test store required');
            }
        }
    }
    if ($plan->release !== []) {
        $registry = $app->make(BlockRegistry::class);
        foreach (['core.text-media', 'studio.pickup-points', 'extension.notice'] as $block) {
            $registry->require($block);
        }
        $store = $plan->profile === 'store';
        if ($store !== isset($registry->blocks['store.offer-grid'])
            || $store !== interface_exists(Checkout::class)
            || $store !== class_exists(ListOffers::class)
            || ! $app->make(SnapshotVerifier::class) instanceof StudioPoints
            || ! $app->make(ActiveGrantUses::class) instanceof ActiveImageUses) {
            throw new RuntimeException('release bindings');
        }
        $app->make(PreparePublication::class);
        $app->make(Publish::class);
        $app->make(ReadPublishedPage::class);
    }
    echo json_encode([
        'profile' => getenv('PROFILE'), 'cached' => $app->configurationIsCached(),
        'configKeys' => $configKeys,
        'bootDeferred' => $beforeConsole,
        'plugins' => array_map(fn ($plugin) => $plugin::class, $plugins),
        'schema' => array_map(fn ($set) => $set->id(), $sets),
        'loaded' => $loaded, 'deferred' => $deferred, 'registrations' => $app->registrations,
        'discovery' => array_column($discovered, 'composerName'),
        'modules' => array_column($compiled, 'composerName'),
        'scope' => $scope->id(), 'gate' => $gate::class, 'allowed' => $decision->allowed,
        'lifecycle' => $app->make(ModuleLifecycle::class)::class,
        'routes' => array_map(fn ($route) => $route->uri(), $app['router']->getRoutes()->getRoutes()),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
} catch (RuntimeException $e) {
    fwrite(STDERR, "$e\n");
    exit(1);
}
