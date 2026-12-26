<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use App\Bridge\Boot\CurrentHost;
use Commerz\Inventory\Facades\Inventory;
use Commerz\Inventory\Items\Data\StockItemId;
use Commerz\Inventory\Locations\Data\LocationId;
use Commerz\Inventory\Stock\Data\ReceiveStock;
use Commerz\Operations\Contracts\Transactions;
use CoreX\Context\Contracts\WorkScopeRunner;
use CoreX\Context\Data\AttemptEvidence;
use CoreX\Context\Data\OperationKey;
use CoreX\Context\Enums\AdmissionKind;
use CoreX\Context\Laravel\DatabaseScopeControl;
use DateTimeImmutable;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Delivery\Installation\Fpm;
use FlexCMS\Delivery\Installation\PlanInstall;
use FlexCMS\Delivery\Recovery\RestrictionJournal;
use FlexCMS\Delivery\Release\Data\PointerState;
use FlexCMS\Delivery\Release\Data\ReleaseIntent;
use FlexCMS\Delivery\Release\DeploymentHealth;
use FlexCMS\Delivery\Release\ReconcileRelease;
use FlexCMS\Delivery\Release\WriteBarrier;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\Publish;
use FlexCMS\Release\LocalAutoload;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Data\DemoRefs;
use FlexStore\Storefront\Events\OutboxDispatcher;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Process;
use Tests\Feature\Publication\PublicationTestCase;
use Tests\Support\Publisher\PublisherKeyring;
use Tests\Support\Publisher\TestReleasePackager;
use Tests\Support\RetryTestCase;
use Tests\Support\RetryTimeline;

require_once dirname(__DIR__, 2).'/Support/RetryTestCase.php';
require_once dirname(__DIR__, 3).'/app/Bridge/Boot/CurrentHost.php';
if (! class_exists(WriteBarrier::class)) {
    require_once dirname(__DIR__, 3).'/tools/release/LocalAutoload.php';
    LocalAutoload::register(dirname(__DIR__, 3));
}

// Only Store needs Stage 0, the verified seed lock and the independent receipt receiver.
class_alias(getenv('PROFILE') === 'store' ? RetryTestCase::class : PublicationTestCase::class,
    __NAMESPACE__.'\\DeploymentFixture');

final class DeploymentHealthTest extends DeploymentFixture
{
    private ?Process $pool = null;

    private ?Process $worker = null;

    private array $host;

    private string $private;

    private string $barrier;

    private string $current;

    private array $pins = [];

    private PublisherKeyring $keys;

    private DemoRefs $demo;

    protected function publicationProviders(): array
    {
        return CurrentHost::PROVIDERS;
    }

    protected function bootstrapAllSchemas(): void
    {
        $this->private = $this->workDir.'/private';
        $this->barrier = $this->workDir.'/shared/write-barrier.json';
        $this->current = $this->workDir.'/current';
        $this->keys = PublisherKeyring::deterministicTestFixture();
        mkdir($this->private, 0700);
        mkdir($this->workDir.'/shared/secrets', 0700, true);
        $this->build('b1', 2);
        symlink($this->workDir.'/b1', $this->current);
        foreach (['control' => 'DB_CONTROL_DATABASE', 'pgsql' => 'DB_DATABASE'] as $alias => $env) {
            $this->guard->resetPublicSchema(DB::connection($alias), getenv($env));
            DB::connection($alias)->statement('grant usage on schema public to site_runtime');
            DB::purge($alias);
            $this->cli('b1', ['artisan', 'flexcms:schema', '--mode=apply', '--connection='.$alias,
                '--database='.getenv($env), '--release=b1', '--json'])->mustRun();
        }
    }

    private function build(string $id, int $sequence): void
    {
        $tree = $this->workDir.'/'.$id;
        mkdir($tree, 0700);
        // Like SeedInstallation, use the exact test profile dependencies in a disposable signed tree.
        (new Process(['cp', '-R', 'vendor', 'composer.json', 'composer.lock', $tree]))->mustRun();
        (new Process([PHP_BINARY, '-d', 'memory_limit=512M', '-r', <<<'BUILD'
            require '/repo/tools/release/prepare.php';
            require '/repo/tools/release/current.php';
            $host = FlexCMS\Release\composeHost($plan, $copyTree, '/t01/clean/theme', $argv[3]);
            file_put_contents('bootstrap/plan.json', json_encode($host, JSON_THROW_ON_ERROR));
            BUILD, '--', $this->profile, '--with-schema-modules', $id], $tree))->mustRun();
        $this->pins[$id] = hash_file('sha256', "$tree/bootstrap/plan.json");
        $this->cli($id, ['artisan', 'modules:compile'])->mustRun();
        $files = ['database/migrations/2026_12_15_000001_create_dlv_install_marker_table.php' => ''];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tree, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[substr($file->getPathname(), strlen($tree) + 1)] = file_get_contents($file->getPathname());
        }
        $signed = TestReleasePackager::buildSignedRelease($this->keys, $this->workDir, $id,
            $this->profile === 'store' ? 'flexstore' : 'flexcms', $this->profile, $sequence, extraFiles: $files);
        file_put_contents("$tree.manifest", $signed['manifestEnvelope']);
    }

    private function cli(string $id, array $args): Process
    {
        return new Process([PHP_BINARY, '-d', 'memory_limit=512M', ...$args], $this->workDir.'/'.$id, [
            'PROFILE_PLAN_SHA256' => $this->pins[$id], 'SITES_INSTALLER_ID' => false,
            'FLEXCMS_LOCK_TOKEN' => false, 'FLEXCMS_PRIVATE_STATE_DIR' => false,
            WriteBarrier::ENV_BARRIER_FILE => $this->barrier,
        ], timeout: 120);
    }

    protected function configureRestrictionJournal(): void
    {
        $directory = $this->workDir.'/c10';
        mkdir($directory, 0700);
        $secret = bin2hex(random_bytes(32));
        (new RestrictionJournal($directory, $secret))->seedBase(self::INSTALL, $this->siteA->physical->restoreEpoch, 0, str_repeat('0', 64));
        config(['media_restrictions' => ['installation_id' => self::INSTALL, 'directory' => $directory, 'secret' => $secret]]);
    }

    protected function compileBlockRegistry(string $releaseId, string $outDir): BlockRegistry
    {
        $tree = $this->workDir.'/'.$releaseId;
        $plan = json_decode(file_get_contents("$tree/bootstrap/plan.json"), true, flags: JSON_THROW_ON_ERROR);

        return BlockRegistry::fromCacheFile("$tree/bootstrap/cache/flex-blocks.php",
            array_map(fn ($path) => "$tree/$path", $plan['release']['roots']), "$tree/bootstrap/views", "$tree/public/assets");
    }

    protected function tearDown(): void
    {
        $this->worker?->stop(1);
        $this->pool?->stop(1);
        if (isset($this->current) && is_link($this->current)) {
            unlink($this->current);
        }
        putenv(WriteBarrier::ENV_BARRIER_FILE);
        parent::tearDown();
    }

    private function startHost(): void
    {
        if ($this->profile === 'store') {
            $this->demo = $this->installDemo();
            app(PlanInstall::class)->release();
        }
        putenv(WriteBarrier::ENV_BARRIER_FILE.'='.$this->barrier);
        $this->host = ['plan' => $this->pins['b1'], 'profile' => $this->profile, 'release' => 'b1',
            'deployment' => getenv('SITES_DEPLOYMENT'), 'tree' => realpath($this->current), 'domain' => 'a.test'];
        foreach (['pgsql' => 'DB_', 'control' => 'DB_CONTROL_'] as $alias => $prefix) {
            $this->host['connections'][$alias] = ['host' => getenv($prefix.'HOST'), 'database' => getenv($prefix.'DATABASE'),
                'username' => 'site_runtime', 'password' => 'Runtime-Test-Password', 'port' => 5432, 'sslMode' => 'disable'];
        }
        foreach (['private/host.json' => json_encode($this->host, JSON_THROW_ON_ERROR),
            'private/topology.json' => file_get_contents($this->topology), 'shared/secrets/app.key' => config('app.key')] as $path => $data) {
            file_put_contents($this->workDir.'/'.$path, $data);
            chmod($this->workDir.'/'.$path, 0600);
        }
        $this->startPool();
        $this->startWorker('b1');
    }

    private function startPool(): void
    {
        $this->pool?->stop(1);
        $socket = $this->private.'/fpm.sock';
        $conf = $this->private.'/pool.conf';
        file_put_contents($conf, "[global]\nerror_log = /proc/self/fd/2\n[site]\nlisten = $socket\nlisten.mode = 0600\n"
            ."pm = static\npm.max_children = 1\nclear_env = yes\nenv[APP_ENV] = testing\nphp_admin_value[memory_limit] = 512M\n"
            ."env[FLEXCMS_CLOSED_POOL] = \$FLEXCMS_CLOSED_POOL\nenv[FLEXCMS_POOL_PLAN] = \$FLEXCMS_POOL_PLAN\n"
            ."env[FLEXCMS_WRITE_BARRIER_FILE] = \$FLEXCMS_WRITE_BARRIER_FILE\n");
        $this->pool = new Process(['php-fpm', '-F', '-y', $conf], realpath($this->current), [
            'FLEXCMS_CLOSED_POOL' => $this->private, 'FLEXCMS_POOL_PLAN' => $this->pins['b1'],
            WriteBarrier::ENV_BARRIER_FILE => $this->barrier,
        ], timeout: null);
        $this->pool->start();
        for ($i = 0; $i < 200 && $this->pool->isRunning(); $i++) {
            if (file_exists($socket)) {
                $this->http('/admin/login')->assertStatus(200);
                $this->http('/_deployment')->assertStatus(200)
                    ->assertJsonPath('plan', $this->pins['b1'])
                    ->assertJsonPath('barrier', (int) is_file($this->barrier));

                return;
            }
            usleep(25000);
        }
        self::fail('fpm_start');
    }

    private function http(string $path, array $fields = []): TestResponse
    {
        [$status,$body,$headers] = Fpm::live($this->private, $this->host)->request($path, $fields);

        return TestResponse::fromBaseResponse(new Response($body, $status, $headers));
    }

    private function startWorker(string $id): void
    {
        $this->worker?->stop(1);
        $this->worker = $this->cli($id, ['artisan', 'queue:work', 'sync', '--sleep=1']);
        $this->worker->start();
        $title = DeploymentHealth::workerTitle($this->pins[$id], $this->barrier);
        for ($i = 0; $i < 200 && $this->worker->isRunning(); $i++) {
            if (str_starts_with((string) @file_get_contents('/proc/'.$this->worker->getPid().'/cmdline'), $title)) {
                return;
            }
            usleep(25000);
        }
        self::fail('worker_start');
    }

    private function health(int $code, array $errors = []): array
    {
        clearstatcache(true);
        $id = basename(realpath($this->current));
        $process = $this->cli($id, ['bootstrap/health.php', $this->workDir, (string) $this->worker->getPid()]);
        $tickets = DB::connection('control')->table('corex_scope_tickets')->count();
        $exit = $process->run();
        self::assertSame($tickets, DB::connection('control')->table('corex_scope_tickets')->count());
        self::assertSame('', $process->getErrorOutput());
        $raw = trim($process->getOutput());
        foreach ([$this->workDir, $this->host['connections']['pgsql']['password'] ?? '',
            $this->host['connections']['control']['password'] ?? ''] as $secret) {
            if ($secret !== '') {
                self::assertStringNotContainsString($secret, $raw);
            }
        }
        self::assertMatchesRegularExpression('/^[a-zA-Z0-9_":,{}\\[\\]]+$/D', $raw);
        $result = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], array_diff(array_keys($result), ['state', 'errors', 'profile', 'blocked', 'php', 'freeMiB',
            'appMigrations', 'controlMigrations', 'openTickets', 'backupWalBytes', 'backupAgeSeconds', 'receiverLag']));
        foreach (array_diff_key($result, array_flip(['state', 'errors', 'profile'])) as $metric) {
            self::assertIsInt($metric);
        }
        self::assertSame($errors, $result['errors']);
        self::assertSame($code, $exit);
        self::assertSame([0 => 'ready', 1 => 'failed', 2 => 'paused'][$code], $result['state']);
        self::assertSame($this->profile, $result['profile']);
        self::assertSame((int) is_file($this->barrier), $result['blocked']);

        return $result;
    }

    private function backup(): void
    {
        // The PG17 side of the stand runs pg_basebackup and pg_verifybackup after this commit boundary.
        $dir = getenv('T42_BACKUP_DIR');
        self::assertTrue(is_string($dir) && is_dir($dir));
        if (is_file("$dir/backup_manifest")) {
            unlink("$dir/backup_manifest");
        }
        touch("$dir/request");
        for ($i = 0; $i < 1200; $i++) {
            if (is_file("$dir/backup_manifest")) {
                copy("$dir/backup_manifest", $this->private.'/backup_manifest');
                chmod($this->private.'/backup_manifest', 0600);

                return;
            }
            usleep(50000);
        }
        self::fail('pg_verifybackup');
    }

    private function write(int $number): void
    {
        $node = 'contact'.$number;
        $revision = $this->sealDocument($node, NodeKind::Page, new PageBody(null, $node, ['title' => 'Synthetic contact'],
            ['main' => new Slot('main', [new Placement('contact-form-'.$number, 'forms.contact', 1, 'default',
                overrides: ['heading' => 'Synthetic form'])])]));
        $this->asPublisherA(function () use ($node, $number, $revision) {
            $candidate = app(PreparePublication::class)->handle($this->siteA, app(Viewer::class),
                new ChangeSet($number === 1 ? null : $number - 1, [$node => ['ru' => $revision->revision]]), 't42-'.$number);
            app(Publish::class)->handle($this->siteA, app(Viewer::class), PublishInput::fromCandidate($candidate, 't42-'.$number));
        });
        $browser = Fpm::live($this->private, $this->host);
        [$status, $page] = $browser->request('/'.$node);
        TestResponse::fromBaseResponse(new Response($page, $status))->assertStatus(200)->assertSee('Synthetic form');
        self::assertSame(1, preg_match('~action="(/forms/contact/[^" ]+)"~', $page, $url));
        self::assertSame(1, preg_match('~name="_token" value="([^" ]+)"~', $page, $token));
        [$status, $body] = $browser->request(html_entity_decode($url[1]), ['_token' => $token[1],
            'text' => 'synthetic-contact-'.$number, 'reply' => 'visitor@example.test']);
        TestResponse::fromBaseResponse(new Response($body, $status))->assertStatus(200);
        self::assertSame($number, DB::table('frm_submissions')->count());
        if ($this->profile === 'store') {
            if ($number === 2) {
                // SeedDemo supplies one unit. The first reservation must survive the rollback.
                $level = $this->stockLevel($this->demo);
                self::assertSame([0, 1], [$level->available, $level->reserved]);
                $this->asAdminA(fn ($scope) => app(Transactions::class)->run(fn () => app(WorkScopeRunner::class)->run($scope, function () {
                    Inventory::stock()->receive(new ReceiveStock(
                        new StockItemId($this->demo->item), new LocationId($this->demo->location), 1, 't42-order-2',
                    ));
                })));
            }
            self::assertSame(1, $this->stockLevel($this->demo)->available);
            auth()->forgetGuards();
            $this->flushSession();
            $flow = $this->prepareQuotedOrder();
            $order = $this->apiPostOrder($flow['guest'], $flow['token'], $flow['confirmBody'], (string) Str::uuid())
                ->assertStatus(201)->assertJsonPath('testMode', true)->json('orderId');
            self::assertSame($number, $this->stockLevel($this->demo)->reserved);
            $event = DB::table('cmz_outbox_messages')->where('aggregate_ref', 'order:'.$order)->sole()->event_id;
            if ($number === 2) {
                self::assertSame(1, $this->health(1, ['receiver'])['receiverLag']);
            }
            $now = RetryTimeline::forEvent($event);
            $this->setReceiverFaults(['fixedNow' => $now->getTimestamp()]);
            self::assertSame(1, app(OutboxDispatcher::class)->relay(1, $now)['delivered']);
            self::assertSame($number, $this->receiverInbox->counts()['effects']);
        }
        $this->assertCleanScopeTickets();
    }

    private function evidence(): array
    {
        $this->assertCleanScopeTickets();
        $data = [
            'epoch' => DB::table('dlv_installations')->sole()->restore_epoch,
            'revision' => DB::connection('control')->table('corex_scope_routes')->sole()->control_revision,
            'documents' => DB::table('cms_revisions')->orderBy('node_id')->pluck('document_hash')->all(),
            'forms' => DB::table('frm_submissions')->orderBy('receipt')->pluck('body', 'receipt')->map(fn ($body) => hash('sha256', $body))->all(),
        ];
        if ($this->profile === 'store') {
            $data['orders'] = DB::table('cmz_orders')->orderBy('id')->pluck('id')->all();
            $data['reservations'] = $this->readInFreshConnection('cmz_stock_reservation_lines')['rows'];
            self::assertCount(count($data['orders']), $data['reservations']);
            foreach ($data['reservations'] as $line) {
                self::assertSame($this->demo->item, $line['stock_item_id']);
                self::assertSame(1, $line['units']);
            }
            $data['receiver'] = $this->receiverInbox->counts();
            self::assertSame(count($data['orders']), $data['receiver']['effects']);
            foreach ($data['orders'] as $order) {
                $event = DB::table('cmz_outbox_messages')->where('aggregate_ref', 'order:'.$order)->sole();
                self::assertNotNull($event->delivered_at);
                self::assertSame($order, $this->receiverInbox->find(self::SOURCE, $event->event_id)?->orderId);
            }
        }

        return $data;
    }

    public function test_control_failure_is_redacted(): void
    {
        $this->startHost();
        [$status, $body] = Fpm::live($this->private, $this->host)->request('/_deployment', [], 'foreign.test');
        TestResponse::fromBaseResponse(new Response($body, $status))->assertStatus(404);
        $this->health(1, ['backup']);
        $this->backup();
        $path = $this->private.'/backup_manifest';
        $original = file_get_contents($path);
        try {
            file_put_contents($path, ' '.$original);
            $this->health(1, ['backup']);
        } finally {
            file_put_contents($path, $original);
        }
        $before = $this->evidence();
        $ok = $this->health(0);
        self::assertGreaterThan(0, $ok['appMigrations']);
        self::assertGreaterThan(0, $ok['controlMigrations']);
        self::assertSame(0, $ok['openTickets']);

        $host = $this->host;
        $host['connections']['control']['port'] = 1;
        file_put_contents($this->private.'/host.json', json_encode($host, JSON_THROW_ON_ERROR));
        try {
            $this->health(1, ['control']);
        } finally {
            file_put_contents($this->private.'/host.json', json_encode($this->host, JSON_THROW_ON_ERROR));
        }
        $this->asAdminA(function ($scope) {
            $control = app(DatabaseScopeControl::class);
            $ticket = $control->acquire($scope, new OperationKey('health-check', 1), AdmissionKind::LocalWrite);
            try {
                self::assertSame(1, $this->health(1, ['tickets'])['openTickets']);
            } finally {
                $control->settle($ticket, new AttemptEvidence('rolled-back', $ticket->id));
            }
        });
        DB::statement('alter table frm_submissions add column incompatible integer');
        try {
            $this->health(1, ['schema']);
        } finally {
            DB::statement('alter table frm_submissions drop column incompatible');
        }
        $this->health(0);
        self::assertSame($before, $this->evidence());
    }

    public function test_stale_pool_and_compatible_rollback(): void
    {
        $this->startHost();
        $this->write(1);
        $this->backup();
        $this->health(0);
        $this->build('b0', 1);
        $this->startWorker('b0');
        $this->health(1, ['worker']);
        $this->startWorker('b1');
        $previousWorker = $this->worker->getPid();
        $this->build('b2', 3);
        $before = $this->evidence();
        $root = $this->workDir;
        $intent = new ReleaseIntent(self::INSTALL, 't42', $this->profile === 'store' ? 'flexstore' : 'flexcms',
            $this->profile, 'b1', "$root/b1.manifest", null, "$root/b1", 'b2', "$root/b2.manifest", null,
            "$root/b2", hash_file('sha256', "$root/b2/bootstrap/schema-plan.json"), 1, $this->current,
            "$root/lock", "$root/operations", $this->barrier, "$root/shared/fallback", $this->keys->trustRoots(),
            ['php' => '8.5', 'laravel' => 13, 'postgresql' => 17, 'os' => 'linux', 'architecture' => php_uname('m')], new DateTimeImmutable);
        $active = fn () => DB::scalar('select count(*) from pg_stat_activity where datname=current_database()
            and pid <> pg_backend_pid() and xact_start is not null');
        $workers = fn () => (int) $this->worker->isRunning();
        $clock = hrtime(true);
        $start = microtime(true);
        $barrier = new WriteBarrier;
        self::assertSame('active_workers_remaining', $barrier->pause($intent, $active, $workers)->reasonCode);
        $this->http('/_deployment')->assertStatus(200)->assertJsonPath('barrier', 1);
        $this->health(2);
        $this->worker->stop(1);
        $this->http('/forms/contact/closed', ['text' => 'blocked'])->assertStatus(503)->assertHeader('X-Write-Barrier', 'active');
        $this->post('https://a.test/forms/contact/closed', [])->assertStatus(503);

        $reconcile = new ReconcileRelease;
        $pool = function (): array {
            $response = $this->http('/_deployment')->assertStatus(200);
            $release = array_search($response->json('plan'), $this->pins, true);
            self::assertIsString($release);

            return ['pid' => $response->json('pid'), 'role' => 'fpm', 'releaseId' => $release];
        };
        $old = $pool();
        $failed = $reconcile->handle($intent, function () {
            foreach (['pgsql', 'control'] as $alias) {
                $this->cli('b2', ['artisan', 'flexcms:schema', '--mode=compare', '--connection='.$alias, '--json'])->mustRun();
            }
        }, function (PointerState $pointer) use ($pool, $old) {
            self::assertSame('b2', $pointer->releaseId);
            self::assertSame(0, $this->cli('b2', ['artisan', '--version'])->run());
            self::assertSame($old, $pool());
            $this->http('/contact1')->assertStatus(200)->assertSee('Synthetic form');
            $this->http('/forms/contact/closed', ['text' => 'blocked'])->assertStatus(503);
            $this->health(1, ['host', 'fpm', 'worker', 'installation']);

            return ['cachesCleared' => false, 'processes' => [$pool()]];
        }, static fn () => self::fail('stale pool reached probes'), countActiveTx: $active, countActiveWorkers: $workers);
        self::assertSame('readiness_failed', $failed->status);
        self::assertSame([$old['pid']], $failed->processes->stalePids);
        self::assertTrue($barrier->isWriteBlocked());
        self::assertSame($before, $this->evidence());

        $rollback = $reconcile->rollbackWithEmergencySwitch($intent, $failed->fallback, $failed->compatibility,
            function () use ($pool, $old) {
                $this->startPool();
                $new = $pool();
                self::assertNotSame($old['pid'], $new['pid']);

                return ['cachesCleared' => $old['pid'] !== $new['pid'], 'processes' => [$new]];
            }, function () use ($before) {
                // CommandStarting rejects queue:work until resume. Check the inactive worker and
                // restart it immediately after the reconciler has lifted the file.
                $this->http('/contact1')->assertStatus(200)->assertSee('Synthetic form');
                $this->health(1, ['worker']);

                return ['drained' => ! $this->worker->isRunning(), 'outcomes' => $this->evidence() === $before];
            }, $start);
        $seconds = (int) ceil((hrtime(true) - $clock) / 1e9);
        self::assertSame('rolled_back_ready', $rollback->status);
        self::assertLessThanOrEqual(120, $seconds);
        self::assertSame("$root/b1", realpath($this->current));
        $this->startWorker('b1');
        self::assertNotSame($previousWorker, $this->worker->getPid());
        $this->health(0);
        self::assertSame($before, $this->evidence());
        $this->write(2);
        $after = $this->evidence();
        self::assertSame($before['epoch'], $after['epoch']);
        self::assertSame($before['revision'], $after['revision']);
        self::assertCount(2, $after['documents']);
        self::assertCount(2, $after['forms']);
        self::assertSame([], array_diff_assoc($before['forms'], $after['forms']));
        self::assertSame([], array_diff($before['documents'], $after['documents']));
        if ($this->profile === 'store') {
            self::assertCount(2, $after['orders']);
            self::assertSame([], array_diff($before['orders'], $after['orders']));
            self::assertContains($before['reservations'][0], $after['reservations']);
            self::assertSame(2, $after['receiver']['postRequests']);
        }
        self::assertSame(0, $this->health(0)['openTickets']);
        file_put_contents(getenv('T42_BACKUP_DIR').'/facts.json', json_encode(['writePauseSeconds' => $seconds,
            'documents' => count($after['documents']), 'submissions' => count($after['forms']),
            'orders' => count($after['orders'] ?? []), 'effects' => $after['receiver']['effects'] ?? 0,
            'epochChanged' => $after['epoch'] !== $before['epoch'], 'openTickets' => 0], JSON_THROW_ON_ERROR));
    }
}
