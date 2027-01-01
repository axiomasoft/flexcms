<?php

declare(strict_types=1);

namespace Tests\Feature\Setup;

use Flex\Setup\Host;
use Flex\Setup\InstallFailure;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;

/**
 * R-22 verification:
 * - Framework bootstrap caches (services, packages, config, routes, events) are isolated per release id.
 * - Switching releases loads a provider added by the new release even when the previous release is cached.
 * - Cache and queue drivers come from host.json with array/sync defaults.
 * - Invalid release ids and driver names fail closed.
 */
final class HostReleaseCacheIsolationTest extends TestCase
{
    /** @var list<string> */
    private const array ENV_KEYS = [
        'PROFILE',
        'PROFILE_PLAN_SHA256',
        'SITES_DEPLOYMENT',
        'SITES_TOPOLOGY',
        'FLEXCMS_RESTORE_EPOCH',
        'APP_SERVICES_CACHE',
        'APP_PACKAGES_CACHE',
        'APP_CONFIG_CACHE',
        'APP_ROUTES_CACHE',
        'APP_EVENTS_CACHE',
        'CACHE_STORE',
        'QUEUE_CONNECTION',
        'LARAVEL_STORAGE_PATH',
        'DB_CONNECTION',
    ];

    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/flexcms_r22_'.bin2hex(random_bytes(4));
        mkdir($this->root.'/private', 0700, true);
        mkdir($this->root.'/shared/secrets', 0700, true);
        file_put_contents($this->root.'/shared/secrets/app.key', 'base64:'.base64_encode(str_repeat('k', 32))."\n");
        chmod($this->root.'/shared/secrets/app.key', 0600);
        file_put_contents($this->root.'/private/topology.json', json_encode([
            'installation' => '01950000-0000-7000-8000-000000000001',
            'deployment' => '01950000-0000-7000-8000-000000000002',
        ], JSON_THROW_ON_ERROR));
        chmod($this->root.'/private/topology.json', 0600);
    }

    protected function tearDown(): void
    {
        foreach (self::ENV_KEYS as $envName) {
            putenv($envName);
            unset($_ENV[$envName], $_SERVER[$envName]);
        }
        if ($this->root !== '' && is_dir($this->root)) {
            (new Filesystem)->deleteDirectory($this->root);
        }
        parent::tearDown();
    }

    public function test_switching_releases_loads_provider_added_by_new_release_despite_cached_previous_release(): void
    {
        $tree1 = $this->createReleaseTree('r1', withProbeProvider: false);
        $tree2 = $this->createReleaseTree('r2', withProbeProvider: true);
        $privateDir = $this->root.'/private';
        $storage = $this->root.'/shared/storage';

        $this->writeHostJson([
            'profile' => 'cms',
            'plan' => str_repeat('a', 64),
            'domain' => 'r22.example.test',
            'release' => 'r1',
            'deployment' => '01950000-0000-7000-8000-000000000002',
            'tree' => $tree1,
        ]);

        $r1Result = $this->bootInSubprocess($privateDir, cacheConfig: true);
        self::assertSame("$storage/bootstrap/r1/services.php", $r1Result['servicesPath']);
        self::assertSame("$storage/bootstrap/r1/packages.php", $r1Result['packagesPath']);
        self::assertSame("$storage/bootstrap/r1/config.php", $r1Result['configPath']);
        self::assertSame("$storage/bootstrap/r1/routes-v7.php", $r1Result['routesPath']);
        self::assertSame("$storage/bootstrap/r1/events.php", $r1Result['eventsPath']);
        self::assertFalse($r1Result['hasProbe']);
        self::assertFileExists("$storage/bootstrap/r1/services.php");
        self::assertFileExists("$storage/bootstrap/r1/config.php");

        // Switch host.json to r2 while keeping r1's cached manifests untouched.
        $this->writeHostJson([
            'profile' => 'cms',
            'plan' => str_repeat('a', 64),
            'domain' => 'r22.example.test',
            'release' => 'r2',
            'deployment' => '01950000-0000-7000-8000-000000000002',
            'tree' => $tree2,
        ]);

        $r2Result = $this->bootInSubprocess($privateDir, cacheConfig: false);
        self::assertSame("$storage/bootstrap/r2/services.php", $r2Result['servicesPath']);
        self::assertSame("$storage/bootstrap/r2/packages.php", $r2Result['packagesPath']);
        self::assertSame("$storage/bootstrap/r2/config.php", $r2Result['configPath']);
        self::assertSame("$storage/bootstrap/r2/routes-v7.php", $r2Result['routesPath']);
        self::assertSame("$storage/bootstrap/r2/events.php", $r2Result['eventsPath']);
        self::assertTrue($r2Result['hasProbe']);
        self::assertSame('loaded-in-r2', $r2Result['probeValue']);
        self::assertFileExists("$storage/bootstrap/r1/services.php");
        self::assertFileExists("$storage/bootstrap/r1/config.php");
    }

    public function test_cache_and_queue_drivers_read_from_host_document_with_defaults(): void
    {
        $tree = $this->createReleaseTree('r-default', withProbeProvider: false);
        $privateDir = $this->root.'/private';

        $this->writeHostJson([
            'profile' => 'cms',
            'plan' => str_repeat('a', 64),
            'domain' => 'r22.example.test',
            'release' => 'r-default',
            'deployment' => '01950000-0000-7000-8000-000000000002',
            'tree' => $tree,
        ]);

        $defaults = $this->bootInSubprocess($privateDir, cacheConfig: false);
        self::assertSame('array', $defaults['cacheDefault']);
        self::assertSame('sync', $defaults['queueDefault']);

        $this->writeHostJson([
            'profile' => 'cms',
            'plan' => str_repeat('a', 64),
            'domain' => 'r22.example.test',
            'release' => 'r-drivers',
            'deployment' => '01950000-0000-7000-8000-000000000002',
            'tree' => $tree,
            'cache' => 'file',
            'queue' => 'database',
        ]);

        $custom = $this->bootInSubprocess($privateDir, cacheConfig: false, testFileCache: true);
        self::assertSame('file', $custom['cacheDefault']);
        self::assertSame('database', $custom['queueDefault']);
        self::assertSame('ok', $custom['fileCacheRoundTrip']);
    }

    public function test_invalid_release_id_and_driver_names_fail_closed(): void
    {
        $privateDir = $this->root.'/private';
        $key = 'base64:'.base64_encode(str_repeat('k', 32));

        foreach ([
            ['release' => '../escape', 'expected' => 'release_id_invalid'],
            ['release' => '', 'expected' => 'release_id_invalid'],
            ['release' => 'r1', 'cache' => '../bad', 'expected' => 'host_cache_invalid'],
            ['release' => 'r1', 'queue' => 123, 'expected' => 'host_queue_invalid'],
        ] as $case) {
            $expected = $case['expected'];
            unset($case['expected']);
            try {
                Host::application($privateDir, $case, $key);
                self::fail("Expected InstallFailure({$expected}).");
            } catch (InstallFailure $e) {
                self::assertSame($expected, $e->getMessage());
            }
        }
    }

    private function createReleaseTree(string $name, bool $withProbeProvider): string
    {
        $repoRoot = dirname(__DIR__, 3);
        $tree = $this->root.'/releases/'.$name;
        mkdir($tree.'/bootstrap', 0700, true);

        foreach (['app', 'config', 'core', 'extra', 'packages', 'resources', 'routes', 'studio', 'bootstrapper', 'vendor', 'artisan', 'composer.json'] as $entry) {
            $source = $repoRoot.'/'.$entry;
            if (file_exists($source)) {
                symlink($source, $tree.'/'.$entry);
            }
        }

        copy($repoRoot.'/bootstrap/app.php', $tree.'/bootstrap/app.php');
        $providersCode = (string) file_get_contents($repoRoot.'/bootstrap/providers.php');

        if ($withProbeProvider) {
            $autoload = <<<'PHP'
<?php
declare(strict_types=1);

final class ReleaseTwoProbeProvider extends \Illuminate\Support\ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('r2.probe.marker', static fn (): string => 'loaded-in-r2');
    }
}
PHP;
            file_put_contents($tree.'/bootstrap/local-autoload.php', $autoload);
            $providersCode = "<?php\n\ndeclare(strict_types=1);\n\nuse App\\Composition\\Compositions;\n\nreturn [...Compositions::providersForBootstrap(), \\ReleaseTwoProbeProvider::class];\n";
        }

        file_put_contents($tree.'/bootstrap/providers.php', $providersCode);

        return $tree;
    }

    /** @param array<string, mixed> $host */
    private function writeHostJson(array $host): void
    {
        file_put_contents($this->root.'/private/host.json', json_encode($host, JSON_THROW_ON_ERROR));
        chmod($this->root.'/private/host.json', 0600);
    }

    /**
     * @return array{
     *     servicesPath: string,
     *     packagesPath: string,
     *     configPath: string,
     *     routesPath: string,
     *     eventsPath: string,
     *     hasProbe: bool,
     *     probeValue: mixed,
     *     cacheDefault: mixed,
     *     queueDefault: mixed,
     *     fileCacheRoundTrip: mixed
     * }
     */
    private function bootInSubprocess(string $privateDir, bool $cacheConfig, bool $testFileCache = false): array
    {
        $script = $this->root.'/boot_probe.php';
        file_put_contents($script, <<<'PHP'
<?php
declare(strict_types=1);

$repoRoot = $argv[1];
$privateDir = $argv[2];
$cacheConfig = $argv[3] === '1';
$testFileCache = $argv[4] === '1';

require $repoRoot.'/vendor/autoload.php';

$app = \Flex\Setup\Host::fromPrivateDir($privateDir);
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if ($cacheConfig) {
    \Illuminate\Support\Facades\Artisan::call('config:cache');
}

$fileCacheRoundTrip = null;
if ($testFileCache) {
    $app->make('cache')->store()->put('r22.probe', 'ok', 60);
    $fileCacheRoundTrip = $app->make('cache')->store()->get('r22.probe');
}

echo json_encode([
    'servicesPath' => $app->getCachedServicesPath(),
    'packagesPath' => $app->getCachedPackagesPath(),
    'configPath' => $app->getCachedConfigPath(),
    'routesPath' => $app->getCachedRoutesPath(),
    'eventsPath' => $app->getCachedEventsPath(),
    'hasProbe' => $app->bound('r2.probe.marker'),
    'probeValue' => $app->bound('r2.probe.marker') ? $app->make('r2.probe.marker') : null,
    'cacheDefault' => $app->make('config')->get('cache.default'),
    'queueDefault' => $app->make('config')->get('queue.default'),
    'fileCacheRoundTrip' => $fileCacheRoundTrip,
], JSON_THROW_ON_ERROR);
PHP);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open(
            [PHP_BINARY, $script, dirname(__DIR__, 3), $privateDir, $cacheConfig ? '1' : '0', $testFileCache ? '1' : '0'],
            $descriptors,
            $pipes,
            dirname(__DIR__, 3),
        );
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        self::assertSame(0, $exitCode, "Subprocess boot failed. stdout={$stdout} stderr={$stderr}");
        $decoded = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array{
         *     servicesPath: string,
         *     packagesPath: string,
         *     configPath: string,
         *     routesPath: string,
         *     eventsPath: string,
         *     hasProbe: bool,
         *     probeValue: mixed,
         *     cacheDefault: mixed,
         *     queueDefault: mixed,
         *     fileCacheRoundTrip: mixed
         * } $decoded */
        return $decoded;
    }
}
