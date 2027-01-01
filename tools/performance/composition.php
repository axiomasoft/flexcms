<?php

declare(strict_types=1);

use App\Composition\Capability;
use App\Composition\Compositions;
use App\Composition\Edition;
use App\Composition\EditionManifest;
use Filament\Support\Assets\AssetManager;
use Flex\AdminKit\Assets\AdminAssetRegistry;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Runtime\Tenancy\CellTenantBinding;
use Flex\Runtime\Tenancy\CellTenantRuntimeFactory;
use Flex\Tenancy\Runtime\Contracts\AccountIsolationMapper;
use Flex\Tenancy\Runtime\Contracts\TenantBindingAuthority;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Symfony\Component\Process\Process;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tests\Support\Topology\CellAccount;

const ROOT = __DIR__.'/../..';

require ROOT.'/vendor/autoload.php';

/** @param list<Capability> $enabled */
function measure(Edition $edition, array $enabled): void
{
    $queries = 0;
    $classesBefore = count(get_declared_classes());
    $initial = memory_get_usage();
    memory_reset_peak_usage();
    $start = hrtime(true);
    $providers = Compositions::providersFor($edition, ...$enabled);
    $app = Application::configure(basePath: dirname(__DIR__, 2))
        ->withProviders($providers, withBootstrapProviders: false)
        ->withRouting()
        ->withExceptions(static function (): void {})
        ->create();
    if ($app->runningInConsole()) {
        throw new RuntimeException('Run the parent benchmark, HTTP bootstrap required.');
    }
    $app->instance('request', Request::create('https://example.test/'));
    // Chatom resolves the tenancy context at boot when both providers are present.
    // Use the same host contract as AssembledDistributedTest, with no physical database.
    $hostFixture = in_array(Capability::Chat, $enabled, true) && in_array(Capability::Tenancy, $enabled, true);
    if ($hostFixture) {
        $binding = new CellTenantBinding(UuidV7::generate(), UuidV7::generate(), 'composition-test', '1');
        $physical = new PhysicalBinding(UuidV7::generate(), $binding->resourceRef, 1, $binding->incarnation, bin2hex(random_bytes(32)));
        $authority = new CellAccount($binding, $physical);
        $app->instance(TenantRuntime::class, CellTenantRuntimeFactory::buildRuntime(static fn (): CellTenantBinding => $binding));
        $app->instance(PhysicalBinding::class, $physical);
        $app->instance(AccountIsolationMapper::class, $authority);
        $app->instance(TenantBindingAuthority::class, $authority);
    }
    $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app): void {
        $config = $app['config'];
        $config->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $config->set('cache.default', 'array');
        $config->set('settings.active_kid', 'k1');
        $config->set('settings.keys', ['k1' => 'base64:'.base64_encode(random_bytes(32))]);
        // Keep connection definitions for registration, never address a live server.
        foreach ($config->get('database.connections') as $name => $connection) {
            if ($connection['driver'] === 'pgsql') {
                $config->set("database.connections.$name", [
                    ...$connection, 'url' => null, 'host' => '/no-flexcms-db-socket',
                ]);
            }
        }
    });
    /** @var Dispatcher $events */
    $events = $app->make('events');
    $events->listen(QueryExecuted::class, static function () use (&$queries): void {
        $queries++;
    });
    $app->make(Kernel::class)->bootstrap();
    $duration = hrtime(true) - $start;
    $used = memory_get_usage() - $initial;
    $peak = memory_get_peak_usage() - $initial;
    $classes = get_declared_classes();
    $sql = $queries;
    $loaded = array_keys($app->getLoadedProviders());
    /** @var array<string, class-string> $deferredServices */
    $deferredServices = $app->getDeferredServices();
    $deferred = array_unique(array_values($deferredServices));
    /** @var array<string, list<mixed>> $eventListeners */
    $eventListeners = $events->getRawListeners();
    $listeners = array_map(count(...), $eventListeners);
    $listeners[QueryExecuted::class]--;
    $bindings = array_filter(array_keys($app->getBindings()), static fn (string $name): bool => str_starts_with($name, 'Flex\\'));
    $routes = $app['router']->getRoutes()->getRoutes();
    $assetResolved = $app->resolved(AssetManager::class);
    $adminResolved = $app->resolved(AdminAssetRegistry::class);
    // Inspect the registries only after all bootstrap counters have been captured.
    $assets = $app->make(AssetManager::class);
    $admin = $app->make(AdminAssetRegistry::class);
    $capabilityClasses = [];
    foreach (Compositions::forEdition($edition)->optionalCapabilities as $capability) {
        $prefix = 'Flex\\'.str_replace(' ', '', ucwords(str_replace('-', ' ', $capability->value))).'\\';
        $capabilityClasses[$capability->value] = array_values(array_filter($classes, static fn (string $class): bool => str_starts_with($class, $prefix)));
    }
    echo json_encode([
        'metrics' => [
            'providers' => count($providers),
            'loaded' => count($loaded),
            'deferred' => count($deferred),
            'listeners' => array_sum($listeners),
            'routes' => count($routes),
            'bindings' => count($bindings),
            'classes' => count($classes) - $classesBefore,
            'sql' => $sql,
            'scripts' => count($assets->getScripts()),
            'styles' => count($assets->getStyles()),
            'admin' => count($admin->registeredEntries()),
        ],
        'samples' => ['boot_ns' => $duration, 'used_bytes' => $used, 'peak_bytes' => $peak],
        'host_fixture' => $hostFixture,
        'providers' => $providers,
        'loaded' => $loaded,
        'deferred' => array_values($deferred),
        'listeners' => $listeners,
        'capability_classes' => $capabilityClasses,
        'resolved_at_boot' => ['filament' => $assetResolved, 'admin' => $adminResolved],
    ], JSON_THROW_ON_ERROR);
}

/** @return array<string, mixed> */
function sample(Edition $edition, string $case): array
{
    $tmp = sys_get_temp_dir().'/flex-composition-'.bin2hex(random_bytes(8));
    mkdir($tmp, 0700);
    $env = ['APP_ENV' => 'testing', 'APP_RUNNING_IN_CONSOLE' => 'false', 'FLEX_INTL_CURSOR_SECRET' => bin2hex(random_bytes(32))];
    foreach (['SERVICES', 'PACKAGES', 'CONFIG', 'ROUTES', 'EVENTS'] as $name) {
        $env["APP_{$name}_CACHE"] = "$tmp/$name.php";
    }
    try {
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=1G', '-d', 'opcache.enable_cli=0', __FILE__, '--worker', $edition->value, $case], ROOT, $env);
        $output = $process->mustRun()->getOutput();

        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    } finally {
        (new Filesystem)->deleteDirectory($tmp);
    }
}

if (($argv[1] ?? '') === '--worker') {
    $edition = Edition::from($argv[2]);
    $enabled = match ($argv[3]) {
        'off' => [],
        'all' => Compositions::forEdition($edition)->optionalCapabilities,
        default => [Capability::from($argv[3])],
    };
    try {
        measure($edition, $enabled);
    } catch (Throwable $error) {
        fwrite(STDERR, $error."\n");
        exit(1);
    }
    exit;
}

$runs = filter_var($argv[1] ?? '3', FILTER_VALIDATE_INT);
if ($runs === false || $runs < 1 || $runs > 31 || $runs % 2 !== 1 || isset($argv[2])) {
    fwrite(STDERR, "Usage: php tools/performance/composition.php [odd-number-of-runs 1..31]\n");
    exit(2);
}
$revision = getenv('FLEXCMS_QA_REVISION');
$result = [
    'sha' => $revision !== false ? $revision : trim((new Process(['git', 'rev-parse', 'HEAD'], ROOT))->mustRun()->getOutput()),
    'kernel' => php_uname('s').' '.php_uname('r'),
    'php' => PHP_VERSION,
    'laravel' => Application::VERSION,
    'architecture' => php_uname('m'),
    'lock_sha256' => hash_file('sha256', ROOT.'/composer.lock'),
    'registry_sha256' => [],
    'runs' => $runs,
    'editions' => [],
];
foreach (['flex-modules.php', 'modules.php'] as $name) {
    $path = ROOT.'/bootstrap/cache/'.$name;
    $result['registry_sha256'][$name] = is_file($path) ? hash_file('sha256', $path) : null;
}
foreach (Edition::cases() as $edition) {
    $dir = ROOT.'/editions/'.$edition->value;
    $manifest = EditionManifest::read($dir.'/edition.json');
    /** @var array{packages:list<string>, optionalCapabilities:list<string>} $metadata */
    $metadata = json_decode((string) file_get_contents($dir.'/edition.json'), true, flags: JSON_THROW_ON_ERROR);
    /** @var array{packages:list<array{name:string}>} $lock */
    $lock = json_decode((string) file_get_contents($dir.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
    $capabilities = array_column(Compositions::forEdition($edition)->optionalCapabilities, 'value');
    if ($edition !== $manifest->edition || $capabilities !== $metadata['optionalCapabilities']) {
        throw new RuntimeException("Composition differs from $dir/edition.json");
    }
    $cases = ['off', ...$capabilities, 'all'];
    $samples = [];
    for ($run = 0; $run < $runs; $run++) {
        foreach ($run % 2 === 0 ? $cases : array_reverse($cases) as $case) {
            $samples[$case][] = sample($edition, $case);
        }
    }
    $off = $samples['off'][0] ?? throw new RuntimeException('Missing baseline');
    $rows = [];
    foreach ($cases as $case) {
        $first = $samples[$case][0] ?? throw new RuntimeException("Missing sample $case");
        $metrics = $first['metrics'];
        if ($metrics['sql'] !== 0) {
            throw new RuntimeException("Unexpected SQL at bootstrap for {$edition->value}/$case");
        }
        $delta = [];
        foreach ($metrics as $key => $value) {
            $delta[$key] = $value - $off['metrics'][$key];
        }
        foreach ($samples[$case] as $measurement) {
            if ($measurement['metrics'] !== $metrics) {
                throw new RuntimeException("Unstable counters for {$edition->value}/$case");
            }
        }
        /** @var non-empty-list<array<string, int>> $series */
        $series = array_column($samples[$case], 'samples');
        $medians = [];
        foreach (array_keys($series[0]) as $key) {
            $values = array_column($series, $key);
            sort($values, SORT_NUMERIC);
            $medians[$key] = $values[intdiv($runs, 2)];
        }
        $added = array_values(array_diff($first['providers'], $off['providers']));
        if ($case !== 'off' && ($added === [] || array_diff($added, $first['loaded'], $first['deferred']) !== [])) {
            throw new RuntimeException("Missing provider for {$edition->value}/$case");
        }
        $rows[$case] = [
            'metrics' => $metrics, 'delta' => $delta, 'median' => $medians, 'samples' => $series,
            'added_providers' => $added,
            'added_loaded' => array_values(array_diff($first['loaded'], $off['loaded'])),
            'added_deferred' => array_values(array_diff($first['deferred'], $off['deferred'])),
            'listener_changes' => array_diff_assoc($first['listeners'], $off['listeners']),
            'resolved_at_boot' => $first['resolved_at_boot'],
            'host_fixture' => $first['host_fixture'],
            'capability_classes' => $first['capability_classes'],
        ];
    }
    $result['editions'][$edition->value] = [
        'manifest_enabled' => array_column($manifest->enabledCapabilities, 'value'),
        'catalogue' => $capabilities,
        'in_lock_or_manifest' => array_values(array_intersect(
            array_map(static fn (string $name): string => "flexcms/$name", $capabilities),
            [...$metadata['packages'], ...array_column($lock['packages'], 'name')],
        )),
        'off_providers' => $off['providers'],
        'cases' => $rows,
    ];
}
echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
