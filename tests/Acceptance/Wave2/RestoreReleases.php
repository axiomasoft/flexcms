<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use App\Bridge\Boot\CurrentHost;
use DateTimeImmutable;
use FlexCMS\Delivery\Bootstrap\ArtifactVerifier;
use FlexCMS\Delivery\Bootstrap\Data\DownloadResult;
use FlexCMS\Delivery\Bootstrap\Data\InstallLocation;
use FlexCMS\Delivery\Bootstrap\StagingTree;
use FlexCMS\Delivery\Release\Data\ReleaseIntent;
use FlexCMS\Delivery\Release\ReconcileRelease;
use FlexCMS\Delivery\Release\WriteBarrier;
use FlexCMS\Delivery\Trust\Data\ReleaseExpectation;
use FlexCMS\Delivery\Trust\Data\VerificationPurpose;
use FlexCMS\Delivery\Trust\EnvelopeVerifier;
use FlexCMS\Delivery\Trust\ReleaseVerifier;
use FlexCMS\Render\Data\BlockRegistry;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\Publisher\PublisherKeyring;

trait RestoreReleases
{
    private InstallLocation $location;

    private ReleaseIntent $release;

    private array $pins = [];

    private ?Process $resident = null;

    protected function publicationProviders(): array
    {
        return CurrentHost::PROVIDERS;
    }

    private function extract(string $dir, string $id, string $attempt): string
    {
        $roots = PublisherKeyring::deterministicTestFixture()->trustRoots();
        self::assertTrue($roots->testOnly);
        $verifier = new EnvelopeVerifier($roots);
        $payload = $verifier->verify(file_get_contents("$dir/manifest.json"), VerificationPurpose::Release);
        $manifest = (new ReleaseVerifier($verifier))->verify($payload, new ReleaseExpectation(
            $this->profile === 'store' ? 'flexstore' : 'flexcms', $this->profile,
            ['php' => '8.5', 'laravel' => 13, 'postgresql' => 17, 'os' => 'linux', 'architecture' => php_uname('m')],
            new DateTimeImmutable, desiredRelease: $id,
        ));
        self::assertSame(trim(file_get_contents(dirname($dir).'/product.sha')), $manifest->sourceCommit);
        self::assertSame(hash_file('sha256', 'composer.lock'), $manifest->composerLockDigest);
        $archive = (new ArtifactVerifier)->verify($manifest,
            new DownloadResult("$dir/application.zip", $manifest->size, $manifest->artifactDigest, 'local'));
        $files = json_decode(file_get_contents("$dir/tree.json"), true, flags: JSON_THROW_ON_ERROR);
        $tree = (new StagingTree)->prepare($archive, $manifest, $this->location, $attempt,
            array_map(static fn ($f) => $f['sha256'], $files));
        self::assertSame($manifest->packageSetDigest, $tree->fileDigests['bootstrap/plan.json']);
        self::assertSame($manifest->schemaPlanDigest, $tree->fileDigests['bootstrap/schema-plan.json']);
        $this->pins[$id] = $manifest;

        return $tree->treeDir;
    }

    protected function bootstrapAllSchemas(): void
    {
        $root = $this->workDir;
        $this->location = new InstallLocation($root);
        $previous = '/pair/previous/'.$this->profile;
        $target = '/pair/'.$this->profile;
        $old = $this->extract($previous, 'b0', 'previous');
        $new = $this->extract($target, 'b1', 'current');
        self::assertLessThan($this->pins['b1']->sequence, $this->pins['b0']->sequence);
        self::assertSame($this->pins['b0']->schemaPlanDigest, $this->pins['b1']->schemaPlanDigest);
        self::assertTrue(symlink($old, $this->location->currentLink));
        mkdir("$root/private/storage/framework/views", 0700, true);
        $pin = $this->pins['b1'];
        $this->release = new ReleaseIntent(self::INSTALL, 'rollback', $pin->product, $this->profile,
            'b0', "$previous/manifest.json", null, $old, 'b1', "$target/manifest.json", null, $new,
            $pin->schemaPlanDigest, 1, $this->location->currentLink, $root, "$root/operations",
            "$root/shared/write-barrier.json", "$root/private/fallback",
            PublisherKeyring::deterministicTestFixture()->trustRoots(), $pin->platform, new DateTimeImmutable);
        foreach (['control' => 'DB_CONTROL_DATABASE', 'pgsql' => 'DB_DATABASE'] as $alias => $env) {
            $this->guard->resetPublicSchema(DB::connection($alias), getenv($env));
            DB::connection($alias)->statement('grant usage on schema public to site_runtime');
            DB::purge($alias);
            $this->schema('b0', $old, $alias, 'apply');
        }
    }

    private function cli(string $id, string $tree, array $args): Process
    {
        $private = $this->location->privateDir;

        return new Process([PHP_BINARY, '-d', 'memory_limit=512M', ...$args], $tree, [
            'PROFILE_PLAN_SHA256' => $this->pins[$id]->packageSetDigest, 'SITES_INSTALLER_ID' => false,
            'SITES_TOPOLOGY' => getenv('SITES_TOPOLOGY'), 'FLEXCMS_LOCK_TOKEN' => false, 'FLEXCMS_PRIVATE_STATE_DIR' => false,
            'APP_SERVICES_CACHE' => "$private/$id-services.php", 'APP_PACKAGES_CACHE' => "$private/$id-packages.php",
            'APP_CONFIG_CACHE' => "$private/$id-config.php", 'LARAVEL_STORAGE_PATH' => "$private/storage",
            WriteBarrier::ENV_BARRIER_FILE => $this->release->barrierFile,
        ], timeout: 120);
    }

    private function schema(string $id, string $tree, string $alias, string $mode): void
    {
        $db = getenv($alias === 'control' ? 'DB_CONTROL_DATABASE' : 'DB_DATABASE');
        $cli = $this->cli($id, $tree, ['artisan', 'flexcms:schema', "--mode=$mode", "--connection=$alias",
            "--database=$db", "--release=$id", '--json']);
        $report = json_decode($cli->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $diff = $mode === 'apply' ? $report['diff'] : $report;
        self::assertTrue($diff['matches']);
        self::assertSame('applied_clean', $diff['state']);
    }

    protected function compileBlockRegistry(string $releaseId, string $outDir): BlockRegistry
    {
        $tree = $this->release->targetTreeDir;
        $plan = json_decode(file_get_contents("$tree/bootstrap/plan.json"), true, flags: JSON_THROW_ON_ERROR);

        return BlockRegistry::fromCacheFile("$tree/bootstrap/cache/flex-blocks.php",
            array_map(fn ($path) => "$tree/$path", $plan['release']['roots']), "$tree/bootstrap/views", "$tree/public/assets");
    }

    // A real booted CLI reader holds the previous plan across the first switch.
    private function reader(string $id): array
    {
        $this->resident?->stop(1);
        clearstatcache(true);
        $tree = realpath($this->release->currentLink);
        $this->resident = $this->cli($id, $tree, ['-r', <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $plan = $app->make(App\Bridge\Boot\ProfileBootPlan::class);
            echo json_encode(['pid'=>getmypid(),'role'=>'cli','releaseId'=>$plan->release['id']]), "\n";
            sleep(120);
            PHP]);
        $this->resident->start();
        self::assertTrue($this->resident->waitUntil(fn ($type, $out) => $type === Process::OUT && str_contains($out, "\n")),
            $this->resident->getErrorOutput());
        $info = json_decode($this->resident->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($this->resident->getPid(), $info['pid']);
        self::assertSame($id, $info['releaseId']);

        return $info;
    }

    private function rollback(): int
    {
        $intent = $this->release;
        $before = $this->businessRows();
        $epoch = $this->siteA->physical->restoreEpoch;
        putenv(WriteBarrier::ENV_BARRIER_FILE.'='.$intent->barrierFile);
        $old = $this->reader('b0');
        $reconcile = new ReconcileRelease;
        $clock = hrtime(true);
        $start = microtime(true);
        $compare = function () use ($intent) {
            foreach (['control', 'pgsql'] as $alias) {
                $this->schema('b1', $intent->targetTreeDir, $alias, 'compare');
            }
        };
        $transactions = function () {
            $active = 0;
            foreach (['control', 'pgsql'] as $name) {
                $active += (int) DB::connection($name)->selectOne('select count(*) n from pg_stat_activity
                    where datname=current_database() and pid<>pg_backend_pid() and xact_start is not null')->n;
            }

            return $active;
        };
        $workers = static function () {
            $workers = 0;
            foreach (glob('/proc/[0-9]*/cmdline') as $file) {
                $cmd = file_get_contents($file);
                $workers += (int) (str_contains($cmd, "artisan\0queue:work") || str_starts_with($cmd, 'flexcms-worker-'));
            }

            return $workers;
        };
        $failed = $reconcile->handle($intent, $compare, function () use ($intent, $old) {
            self::assertSame($intent->targetTreeDir, readlink($intent->currentLink));
            self::assertTrue($this->resident->isRunning());
            $this->post('https://a.test/forms/contact/blocked', [])->assertStatus(503)
                ->assertHeader('X-Write-Barrier', 'active');

            return ['cachesCleared' => false, 'processes' => [$old]];
        }, static fn () => self::fail('stale reader passed'), countActiveTx: $transactions, countActiveWorkers: $workers);
        self::assertSame('readiness_failed', $failed->status, $failed->reasonCode);
        self::assertSame([$old['pid']], $failed->processes->stalePids);
        self::assertTrue((new WriteBarrier)->isWriteBlocked());
        $result = $reconcile->rollbackWithEmergencySwitch($intent, $failed->fallback, $failed->compatibility,
            function () use ($old) {
                $new = $this->reader('b0');

                return ['cachesCleared' => $new['pid'] !== $old['pid'], 'processes' => [$new]];
            }, function () use ($intent, $before) {
                self::assertSame($intent->previousTreeDir, realpath($intent->currentLink));
                foreach (['control', 'pgsql'] as $alias) {
                    $this->schema('b0', $intent->previousTreeDir, $alias, 'compare');
                }

                return ['reader' => $this->resident->isRunning(), 'outcomes' => $this->businessRows() === $before];
            }, $start);
        $seconds = (int) ceil((hrtime(true) - $clock) / 1e9);
        self::assertSame('rolled_back_ready', $result->status);
        self::assertFalse((new WriteBarrier)->isWriteBlocked());
        self::assertSame($epoch, DB::table('dlv_installations')->sole()->restore_epoch);
        self::assertSame(1, DB::connection('control')->table('corex_scope_routes')->sole()->control_revision);
        self::assertLessThanOrEqual(120, $seconds);
        // Return to the signed b1 matching the installation marker before taking B0.
        $clock = hrtime(true);
        $forward = new ReleaseIntent(...array_replace((array) $intent, ['operationId' => 'resume-b1']));
        $ready = $reconcile->handle($forward, $compare, function () {
            $pid = $this->resident->getPid();
            $new = $this->reader('b1');

            return ['cachesCleared' => $pid !== $new['pid'], 'processes' => [$new]];
        }, fn () => ['reader' => $this->resident->isRunning(), 'outcomes' => $this->businessRows() === $before],
            countActiveTx: $transactions, countActiveWorkers: $workers);
        self::assertSame('ready', $ready->status, $ready->reasonCode);
        self::assertSame($intent->targetTreeDir, realpath($intent->currentLink));
        self::assertSame($epoch, DB::table('dlv_installations')->sole()->restore_epoch);
        $seconds = max($seconds, (int) ceil((hrtime(true) - $clock) / 1e9));
        self::assertLessThanOrEqual(120, $seconds);
        $this->resident->stop(1);

        return $seconds;
    }

    protected function tearDown(): void
    {
        $this->resident?->stop(1);
        putenv(WriteBarrier::ENV_BARRIER_FILE);
        if (isset($this->location) && is_link($this->location->currentLink)) {
            unlink($this->location->currentLink);
        }
        parent::tearDown();
    }
}
