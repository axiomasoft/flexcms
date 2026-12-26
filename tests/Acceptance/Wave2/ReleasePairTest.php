<?php

declare(strict_types=1);

namespace FlexCMS\Tests\Acceptance\Wave2;

use DateTimeImmutable;
use FlexCMS\Delivery\Bootstrap\ArtifactVerifier;
use FlexCMS\Delivery\Bootstrap\BootstrapException;
use FlexCMS\Delivery\Bootstrap\Data\DownloadResult;
use FlexCMS\Delivery\Bootstrap\Data\InstallLocation;
use FlexCMS\Delivery\Bootstrap\Data\VerifiedArchive;
use FlexCMS\Delivery\Bootstrap\Data\VerifiedTree;
use FlexCMS\Delivery\Bootstrap\EmergencySwitch;
use FlexCMS\Delivery\Bootstrap\ReleaseLock;
use FlexCMS\Delivery\Bootstrap\StagingTree;
use FlexCMS\Delivery\Release\CheckCompatibility;
use FlexCMS\Delivery\Release\CurrentPointer;
use FlexCMS\Delivery\Release\Data\ReleaseIntent;
use FlexCMS\Delivery\Release\PlanFallback;
use FlexCMS\Delivery\Release\ReleaseException;
use FlexCMS\Delivery\Release\WriteBarrier;
use FlexCMS\Delivery\Schema\DisposableDatabaseGuard;
use FlexCMS\Delivery\Schema\SchemaComposition;
use FlexCMS\Delivery\Trust\Data\ReleaseExpectation;
use FlexCMS\Delivery\Trust\Data\VerificationPurpose;
use FlexCMS\Delivery\Trust\Data\VerifiedManifest;
use FlexCMS\Delivery\Trust\EnvelopeVerifier;
use FlexCMS\Delivery\Trust\ReleaseVerifier;
use FlexCMS\Release\CompileProfile;
use FlexCMS\Release\LocalAutoload;
use FlexCMS\Release\ProfileInput;
use FlexCMS\Release\ReadWorkspace;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\Publisher\PublisherKeyring;

use function FlexCMS\Release\readJson;

require_once dirname(__DIR__, 3).'/tools/release/CompileProfile.php';
if (! class_exists(WriteBarrier::class)) {
    require_once dirname(__DIR__, 3).'/tools/release/LocalAutoload.php';
    LocalAutoload::register(dirname(__DIR__, 3));
}
require_once dirname(__DIR__, 2).'/Support/Publisher/PublisherKeyring.php';

final class ReleasePairTest extends TestCase
{
    private const string PIN = 'f29f9fdecae70edb51129806df8e60106b707f67';

    private const string CONTENT_DELTA_DIGEST = 'f268b9e244969cec3badde06426d48754bc14d51697cee496173924ba3d372fb';

    private const array CONNECTIONS = ['control' => 'test_control', 'pgsql' => 'test_pgsql'];

    private string $profile;

    private InstallLocation $location;

    protected function setUp(): void
    {
        $this->profile = (string) getenv('PROFILE');
        self::assertContains($this->profile, ['cms', 'store', 'studio']);
        $this->location = new InstallLocation(sys_get_temp_dir().'/pair-'.bin2hex(random_bytes(8)));
        mkdir($this->location->rootDir, 0700);
    }

    protected function tearDown(): void
    {
        (new StagingTree)->cleanupAttempt($this->location->rootDir);
    }

    public function test_pinned_profile_and_exclusive_writers(): void
    {
        $workspace = (new ReadWorkspace)->read('/repo/profiles/workspace.json');
        $plan = (new CompileProfile)->handle(new ProfileInput($this->profile, getcwd(), $workspace));
        $lock = array_column(readJson('composer.lock')['packages'], null, 'name');
        $commerce = array_values(preg_grep('~^axiomasoft/commerz~', array_keys($lock)));
        $expected = ['axiomasoft/commerz', 'axiomasoft/commerz-catalog', 'axiomasoft/commerz-inventory',
            'axiomasoft/commerz-pricing', 'axiomasoft/commerz-sales', 'axiomasoft/commerz-shipping'];
        self::assertSame($this->profile === 'store' ? $expected : [], $commerce);
        foreach ($commerce as $name) {
            $pin = $workspace->origins[$name];
            self::assertSame(self::PIN, $pin['commit']);
            self::assertSame('0.1.20261217', $pin['version']);
            self::assertSame($pin['sha256'], hash_file('sha256', '/dist/'.$pin['sha256'].'.zip'));
        }
        $writers = $plan->writers;
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('two writers media');
        CompileProfile::claim($writers, 'media', 'studio/other');
    }

    public function test_rejects_unsafe_cached_configuration(): void
    {
        $cache = $this->location->rootDir.'/config.php';
        $env = ['APP_CONFIG_CACHE' => $cache, 'T43_LOCAL_ONLY' => '1'];
        $php = [PHP_BINARY, '-d', 'memory_limit=512M'];
        (new Process([...$php, 'artisan', 'config:cache'], getcwd(), $env))->mustRun();
        $probe = [...$php, '/repo/tools/release/probe.php'];
        (new Process($probe, getcwd(), $env))->mustRun();
        $config = require $cache;
        if ($this->profile === 'store') {
            $config['storefront']['receiver']['testMode'] = false;
            $reason = 'local test store required';
        } else {
            $config['mail']['default'] = 'smtp';
            $reason = 'local test profile required';
        }
        file_put_contents($cache, '<?php return '.var_export($config, true).';');
        $rejected = new Process($probe, getcwd(), $env);
        self::assertSame(1, $rejected->run());
        self::assertStringContainsString($reason, $rejected->getErrorOutput());
    }

    public function test_isolated_composition_and_compatible_return(): void
    {
        if ($this->profile === 'studio') {
            self::assertSame(['profile' => 'studio'], Yaml::parse("profile: studio\n"));
            self::assertFileDoesNotExist('/release/application.zip');
            self::assertFileDoesNotExist('/previous/application.zip');

            return;
        }

        self::assertFalse(class_exists(Yaml::class));
        [$previous, $old] = $this->unpack('/previous', 'b0', (string) getenv('BASE_SHA'));
        self::assertTrue(symlink($old->treeDir, $this->location->currentLink));
        [$target, $first] = $this->unpack('/release', 'b1', (string) getenv('CANDIDATE_SHA'));
        self::assertLessThan($target->sequence, $previous->sequence);
        self::assertNotSame($previous->artifactDigest, $target->artifactDigest);
        self::assertSame($previous->schemaPlanDigest, $target->schemaPlanDigest);
        self::assertSame($old->fileDigests['profiles/schema-map.json'], $first->fileDigests['profiles/schema-map.json']);

        $copy = $this->location->rootDir.'/changed.zip';
        copy('/release/application.zip', $copy);
        $handle = fopen($copy, 'r+b');
        self::assertSame(1, fwrite($handle, 'X'));
        fclose($handle);
        try {
            $this->verifyArchive($target, $copy);
            self::fail('Same release and size with different bytes');
        } catch (BootstrapException $error) {
            self::assertSame('archive_digest_mismatch', $error->errorCode);
        }

        $archive = $this->verifyArchive($target, '/release/application.zip');
        $second = (new StagingTree)->prepare($archive, $target, $this->location, 'repeat', $first->fileDigests);
        self::assertSame($first->treeDigest, $second->treeDigest);
        foreach ([$first, $second] as $tree) {
            $this->checkPlans($target, $tree);
        }
        $assets = readJson($second->treeDir.'/public/build/manifest.json');
        self::assertNotEmpty($assets);
        $asset = array_key_first($assets);
        self::assertStringStartsWith('public/assets/', $asset);
        self::assertTrue(unlink($second->treeDir.'/'.$asset));
        $compatibility = new CheckCompatibility;
        try {
            $compatibility->assess($this->intent($target, $old, $second));
            self::fail('Missing asset allowed');
        } catch (ReleaseException $error) {
            self::assertSame('tree_expanded_size_mismatch', $error->reasonCode);
        }
        self::assertSame($old->treeDir, readlink($this->location->currentLink));
        $this->returnToPrevious($this->intent($target, $old, $first), $previous, $target);
    }

    private function verifyArchive(VerifiedManifest $manifest, string $file): VerifiedArchive
    {
        return (new ArtifactVerifier)->verify($manifest,
            new DownloadResult($file, $manifest->size, $manifest->artifactDigest, 'local'));
    }

    /** @return array{VerifiedManifest, VerifiedTree} */
    private function unpack(string $dir, string $id, string $source): array
    {
        $roots = PublisherKeyring::deterministicTestFixture()->trustRoots();
        self::assertTrue($roots->testOnly);
        $env = new EnvelopeVerifier($roots);
        $payload = $env->verify(file_get_contents("$dir/manifest.json"), VerificationPurpose::Release);
        $manifest = (new ReleaseVerifier($env))->verify($payload, new ReleaseExpectation(
            $this->profile === 'store' ? 'flexstore' : 'flexcms', $this->profile,
            ['php' => '8.5', 'laravel' => 13, 'postgresql' => 17, 'os' => 'linux', 'architecture' => php_uname('m')],
            new DateTimeImmutable, desiredRelease: $id,
        ));
        self::assertSame($source, $manifest->sourceCommit);
        self::assertSame(hash_file('sha256', 'composer.lock'), $manifest->composerLockDigest);
        self::assertSame(hash_file('sha256', "$dir/plan.json"), $manifest->packageSetDigest);
        $tree = (new StagingTree)->prepare($this->verifyArchive($manifest, "$dir/application.zip"),
            $manifest, $this->location, $id, array_map(static fn ($f) => $f['sha256'], readJson("$dir/tree.json")));
        $root = $tree->treeDir;
        // prepare.php copies the release host outside app/. Pin it on both sides of rollback.
        self::assertSame(hash_file('sha256', '/repo/app/Bridge/Boot/ProfileServiceProvider.php'),
            $tree->fileDigests['bootstrap/ProfileServiceProvider.php'], "Release host drift in $id");
        $plan = readJson("$root/bootstrap/plan.json");
        self::assertSame($id, $plan['release']['id']);
        self::assertSame($this->profile, $plan['profile']);
        self::assertSame($plan['schemaMap'], $tree->fileDigests['profiles/schema-map.json']);
        $spec = readJson("$root/profiles/schema-map.json")['profiles'][$this->profile];
        SchemaComposition::verifyFiles($spec['schemaModules'], $root);
        self::assertSame(SchemaComposition::CURRENT, array_map(static fn ($m) => $m['version'], $spec['schemaModules']));
        $contentMap = readJson("$root/packages/content/schema-map.json");
        self::assertSame(self::CONTENT_DELTA_DIGEST, $contentMap['releases']['v1']['deltaDigest']);
        self::assertSame(hash_file('sha256', '/repo/packages/content/schema-map.json'),
            $tree->fileDigests['packages/content/schema-map.json']);
        $workspace = (new ReadWorkspace)->read('/repo/profiles/workspace.json');
        $compiled = (new CompileProfile)->handle(new ProfileInput($this->profile, $root, $workspace));
        self::assertFalse(readJson("$root/vendor/composer/installed.json")['dev']);
        self::assertSame($compiled->providers, $plan['providers']);
        self::assertSame($compiled->writers, $plan['writers']);
        self::assertDirectoryDoesNotExist("$root/vendor/symfony/yaml");
        self::assertDirectoryDoesNotExist("$root/projects");
        foreach (readJson("$root/public/build/manifest.json") as $path => $hash) {
            self::assertSame($hash, $tree->fileDigests[$path], $path);
        }
        $store = $this->profile === 'store';
        self::assertSame($store, isset($spec['sets']['flexcms/storefront:tenant']));
        if ($store) {
            self::assertSame(readJson('/repo/packages/storefront/schema-delta.json')['deltaDigest'],
                $spec['sets']['flexcms/storefront:tenant']['deltaDigest']);
        } else {
            self::assertSame([], preg_grep('~^(vendor/axiomasoft/commerz|packages/storefront/|bootstrap/Storefront)|/(flex-?crm|test-studio)/~i',
                array_keys($tree->fileDigests)));
            self::assertSame([], preg_grep('~commerz|storefront~i', array_keys($spec['sets'])));
        }

        return [$manifest, $tree];
    }

    private function cli(VerifiedManifest $manifest, string $root, array $arguments): string
    {
        $private = $this->location->privateDir;
        $cache = $private.'/'.basename(dirname($root));
        if (! is_dir("$private/storage/framework/views")) {
            mkdir("$private/storage/framework/views", 0700, true);
        }
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=512M', '-d', 'display_errors=stderr', ...$arguments],
            $root, ['PROFILE_PLAN_SHA256' => $manifest->packageSetDigest, 'SITES_INSTALLER_ID' => false,
                'APP_SERVICES_CACHE' => "$cache-services.php", 'APP_PACKAGES_CACHE' => "$cache-packages.php",
                'APP_CONFIG_CACHE' => "$cache-config.php", 'LARAVEL_STORAGE_PATH' => "$private/storage",
                'FLEXCMS_WRITE_BARRIER_FILE' => $this->location->sharedDir.'/barrier.json'], timeout: 120);
        $process->run();
        self::assertTrue($process->isSuccessful(), substr($process->getErrorOutput().$process->getOutput(), 0, 1300));

        return $process->getOutput();
    }

    private function schema(VerifiedManifest $manifest, string $root, string $mode, string $connection): array
    {
        $output = $this->cli($manifest, $root, ['artisan', 'flexcms:schema', "--mode=$mode", "--connection=$connection",
            '--database='.self::CONNECTIONS[$connection], '--release='.$manifest->releaseId, '--json']);

        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }

    private function checkPlans(VerifiedManifest $manifest, VerifiedTree $tree): void
    {
        $root = $tree->treeDir;
        $facts = $this->cli($manifest, $root, ['/repo/tools/release/probe.php']);
        self::assertSame(file_get_contents('/release/cold.json'), $facts);
        foreach (self::CONNECTIONS as $alias => $database) {
            $built = readJson("/release/$alias.json");
            $loaded = $this->schema($manifest, $root, 'plan', $alias);
            // PlanSchema includes the absolute migration path in its machine-specific digest.
            foreach ($loaded['migrations'] as &$migration) {
                self::assertStringStartsWith($root.'/', $migration['path']);
                $relative = substr($migration['path'], strlen($root) + 1);
                self::assertSame($tree->fileDigests[$relative], $migration['sha256']);
                $migration['path'] = '/build/'.$relative;
            }
            unset($migration, $built['planDigest'], $loaded['planDigest']);
            self::assertSame($built, $loaded);
            self::assertSame([], $loaded['compatibilityIssues']);
        }
    }

    private function intent(VerifiedManifest $target, VerifiedTree $previous, VerifiedTree $next): ReleaseIntent
    {
        $loc = $this->location;

        return new ReleaseIntent('local', 't43', $target->product, $this->profile,
            'b0', '/previous/manifest.json', null, $previous->treeDir,
            'b1', '/release/manifest.json', null, $next->treeDir, $target->schemaPlanDigest, 1,
            $loc->currentLink, $loc->rootDir, $loc->privateDir.'/operations', $loc->sharedDir.'/barrier.json',
            $loc->privateDir.'/fallback', PublisherKeyring::deterministicTestFixture()->trustRoots(),
            $target->platform, new DateTimeImmutable);
    }

    private function returnToPrevious(ReleaseIntent $intent, VerifiedManifest $previous, VerifiedManifest $target): void
    {
        $report = (new CheckCompatibility)->assess($intent);
        self::assertTrue($report->compatible, $report->reasonCode);
        self::assertSame('testing', getenv('APP_ENV'));
        self::assertSame('1', getenv('FLEXCMS_DISPOSABLE_TEST_DB'));
        $guard = DisposableDatabaseGuard::fromEnvironment();
        $connections = [];
        foreach (self::CONNECTIONS as $alias => $database) {
            $control = $alias === 'control';
            $host = getenv($control ? 'DB_CONTROL_HOST' : 'DB_HOST');
            self::assertSame('t43-'.$alias, $host);
            self::assertNotSame($host, gethostbyname($host));
            $prefix = $control ? 'DB_CONTROL_' : 'DB_';
            self::assertSame($database, getenv($prefix.'DATABASE'));
            $db = new PDO("pgsql:host=$host;dbname=$database", getenv($prefix.'USERNAME'), getenv($prefix.'PASSWORD'));
            $guard->assertDisposable(new PostgresConnection($db, $database), $database);
            self::assertSame(17, (int) $db->query("select current_setting('server_version_num')::int / 10000")->fetchColumn());
            self::assertSame(getenv($control ? 'T09_CONTROL_CLUSTER' : 'T09_APP_CLUSTER'),
                $db->query('select system_identifier::text from pg_control_system()')->fetchColumn());
            $connections[$alias] = $db;
        }
        self::assertNotSame(getenv('T09_APP_CLUSTER'), getenv('T09_CONTROL_CLUSTER'));
        $locks = new ReleaseLock;
        $lock = $locks->acquire($this->location, $intent->operationId);
        try {
            $pause = (new WriteBarrier)->pause($intent, static function () use ($connections): int {
                $active = 0;
                foreach ($connections as $connection) {
                    $active += (int) $connection->query('select count(*) from pg_stat_activity where datname=current_database()
                        and pid <> pg_backend_pid() and xact_start is not null')->fetchColumn();
                }

                return $active;
            }, static function (): int {
                $workers = 0;
                foreach (glob('/proc/[0-9]*/cmdline') as $file) {
                    $cmd = file_get_contents($file);
                    if ($cmd === false) {
                        throw new \RuntimeException('worker probe failed');
                    }
                    $workers += (int) (str_contains($cmd, "artisan\0queue:work") || str_starts_with($cmd, 'flexcms-worker-'));
                }

                return $workers;
            });
            self::assertTrue($pause->paused, $pause->reasonCode);
            $pointer = new CurrentPointer;
            $old = $pointer->inspect($intent->currentLink);
            $fallback = (new PlanFallback)->prepare($report, $old, $intent->previousManifestPath, null,
                $intent->targetTreeDir, $intent->fallbackDir, $intent->trustRoots, $pause->paused);
            foreach (self::CONNECTIONS as $alias => $database) {
                $applied = $this->schema($target, $intent->targetTreeDir, 'apply', $alias);
                self::assertTrue($applied['diff']['matches']);
                if ($alias === 'pgsql') {
                    $tables = array_keys($applied['diff']['snapshot']['relations']);
                    foreach (['cmz_', 'str_'] as $prefix) {
                        self::assertSame($this->profile === 'store', (bool) preg_grep('/^'.$prefix.'/', $tables));
                    }
                }
            }
            $pointer->switchTo($intent->targetTreeDir, 'b1', $old, $lock);
            self::assertSame($intent->targetTreeDir, readlink($intent->currentLink));
            (new EmergencySwitch(trustRoots: $intent->trustRoots))->restore($fallback, $lock);
            self::assertSame($intent->previousTreeDir, readlink($intent->currentLink));
            clearstatcache(true);
            $root = realpath($intent->currentLink);
            self::assertSame($intent->previousTreeDir, $root);
            $probe = ['/repo/tools/release/probe.php'];
            self::assertSame(file_get_contents('/previous/cold.json'), $this->cli($previous, $root, $probe));
            $this->cli($previous, $root, ['artisan', 'config:cache']);
            self::assertSame(file_get_contents('/previous/warm.json'), $this->cli($previous, $root, $probe));
            foreach (self::CONNECTIONS as $alias => $database) {
                $diff = $this->schema($previous, $root, 'compare', $alias);
                self::assertSame('applied_clean', $diff['state']);
            }
            self::assertSame(0, (int) $connections['control']->query("select count(*) from corex_scope_tickets
                where state in ('outstanding','unknown','conflicting')")->fetchColumn());
            self::assertNotFalse(file_put_contents('reports/compatibility.json', json_encode($report, JSON_THROW_ON_ERROR)));
        } finally {
            $locks->release($lock);
        }
    }
}
