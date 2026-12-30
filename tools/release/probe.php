<?php

declare(strict_types=1);

use Commerz\Sales\Checkout\Contracts\Checkout;
use Filament\Contracts\Plugin;
use FlexCMS\Dam\Contracts\AssetUsageProvider;
use FlexCMS\Foundation\Context\Data\AccountRef;
use FlexCMS\Foundation\Context\Data\TenantContext;
use FlexCMS\Media\Usage\CmsPlacementUsageProvider;
use FlexCMS\Publication\Adapters\StudioPoints;
use FlexCMS\Publication\Contracts\SnapshotVerifier;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\Publish;
use FlexCMS\Publication\Queries\ReadPublishedPage;
use FlexCMS\Release\Support\CapturedApplication;
use FlexCMS\Release\Support\ProfileBootPlan;
use FlexCMS\Render\Data\BlockRegistry;
use FlexStore\Core\Queries\ListOffers;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Packman\Modules\Contracts\Definition\ModuleDiscovery;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Contracts\Lifecycle\ModuleLifecycle;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Data\Migration\SchemaSet;
use Symfony\Component\Yaml\Yaml;

$cwd = getcwd();
if ($cwd === false) {
    fwrite(STDERR, "missing cwd\n");
    exit(1);
}
require $cwd.'/vendor/autoload.php';
try {
    $app = require $cwd.'/bootstrap/app.php';
    assert($app instanceof CapturedApplication);
    $kernel = $app->make(Kernel::class);
    $beforeConsole = [];
    $app->booted(function () use ($app, &$beforeConsole): void {
        $beforeConsole = $app->getDeferredServices();
        ksort($beforeConsole);
    });
    $kernel->bootstrap();
    $cliArgs = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
    if (count($cliArgs) > 1 && is_string($cliArgs[1])) {
        $code = $kernel->call($cliArgs[1]);
        echo $kernel->output();
        exit($code);
    }
    $gate = $app->make(ModuleActivationGate::class);
    // Offline composition checks have no installed tenant. Never resolve a live site here.
    $scope = new TenantContext(
        new AccountRef('offline', 'offline', 'inactive', [], []), boxed: true
    );
    $decision = $gate->check($scope, 'flexcms/dam', 'standard');
    $discovered = $app->make(ModuleDiscovery::class)->discover();
    $compiled = $app->make(ModuleRegistry::class)->all();
    $sets = $app->make(SchemaSets::class)->all();
    $adminPanel = Filament\Facades\Filament::getPanel('admin');
    $plugins = $adminPanel !== null ? $adminPanel->getPlugins() : [];
    $loaded = array_keys($app->getLoadedProviders());
    sort($loaded);
    $config = $app->make(Repository::class);
    $configKeys = array_keys($config->all());
    sort($configKeys);
    $deferred = $app->getDeferredServices();
    ksort($deferred);
    $plan = $app->make(ProfileBootPlan::class);
    if ($plan->release !== [] || getenv('T43_LOCAL_ONLY') === '1') {
        // Inspect the effective configuration on both cold and cached boots. Never log secrets.
        $mailer = $config->get('mail.default');
        $mailerName = is_string($mailer) ? $mailer : '';
        if (! $app->environment('testing') || ! in_array($mailerName, ['log', 'array'], true)
            || $config->get("mail.mailers.$mailerName.transport") !== $mailerName
            || $config->get('app.url') !== 'http://localhost'
            || (bool) $config->get('logging.channels.slack.url')
            || (bool) $config->get('services.slack.notifications.channel')
            || (bool) $config->get('mail.mailers.smtp.url')
            || $config->get('mail.mailers.smtp.host') !== '127.0.0.1'
            || class_exists(Yaml::class) !== ($plan->profile === 'studio')) {
            throw new RuntimeException('local test profile required');
        }
        if ($plan->profile === 'store') {
            $receiver = $config->get('storefront.receiver');
            if ($config->get('storefront.testMode') !== true || $config->get('storefront.pickup.provider') !== 'local'
                || $config->get('commerz-sales.orders.payment_due_minutes') !== null
                || ! is_array($receiver)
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
            || ! $app->make(AssetUsageProvider::class) instanceof CmsPlacementUsageProvider) {
            throw new RuntimeException('release bindings');
        }
        $app->make(PreparePublication::class);
        $app->make(Publish::class);
        $app->make(ReadPublishedPage::class);
    }
    $router = $app->make(Router::class);
    echo json_encode([
        'profile' => getenv('PROFILE'), 'cached' => $app->configurationIsCached(),
        'configKeys' => $configKeys,
        'bootDeferred' => $beforeConsole,
        'plugins' => array_map(static fn (Plugin $plugin): string => $plugin::class, $plugins),
        'schema' => array_map(static fn (SchemaSet $set): string => $set->id(), $sets),
        'loaded' => $loaded, 'deferred' => $deferred, 'registrations' => $app->registrations,
        'discovery' => array_column($discovered, 'composerName'),
        'modules' => array_column($compiled, 'composerName'),
        'scope' => $scope->id(), 'gate' => $gate::class, 'allowed' => $decision->allowed,
        'lifecycle' => $app->make(ModuleLifecycle::class)::class,
        'routes' => array_map(static fn (Route $route): string => $route->uri(), $router->getRoutes()->getRoutes()),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
} catch (RuntimeException $e) {
    fwrite(STDERR, "$e\n");
    exit(1);
}
