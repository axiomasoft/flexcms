<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Dam\Internal\Support\MediaConfigSection;
use Flex\Dam\Internal\Support\MediaOptions;
use Flex\Dam\MediaServiceProvider;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Contracts\WorkScopeRunner;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ExecutionContextRunner;
use Flex\Foundation\Context\Laravel\DatabaseScopeControl;
use Flex\Foundation\Context\Laravel\WorkAuthentication;
use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Foundation\Scheduling\Contracts\DueWakeupHandler;
use Flex\Foundation\Scheduling\Contracts\DueWakeupSweeper;
use Flex\Foundation\Scheduling\Contracts\WakeupScheduler;
use Flex\Foundation\Scheduling\Data\WakeupDelivery;
use Flex\Foundation\Scheduling\Data\WakeupRequest;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Scheduler\Internal\SchedulerOptions;
use Flex\Scheduler\SchedulerServiceProvider;
use Flex\Setup\SetupPhysicalBindingVerifier;
use Flex\System\Release\WriteBarrier;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Packman\Config\ConfigCompiler;
use Packman\Config\Data\CompileContext;
use Packman\Config\Exceptions\InvalidConfiguration;
use RuntimeException;
use Tenant\Data\Context\Purpose;
use Tests\Support\AssembledAppTestCase;
use Tests\Support\TestEnvironment;

final class BackgroundScheduleTest extends AssembledAppTestCase
{
    private const string EPOCH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private static int $wakeupHits = 0;

    private string $controlSchema = '';

    private string $deploymentId = '';

    private string $topologyFile = '';

    protected function setUp(): void
    {
        self::$wakeupHits = 0;
        parent::setUp();
        $this->app['config']->set('flex-scheduler.handlers', [
            'test.schedule_ping' => [
                'handler' => RecordingWakeupHandler::class,
                'version' => '1',
            ],
        ]);
        $this->app->forgetInstance(SchedulerOptions::class);

        $this->controlSchema = 'sched_ctrl_'.bin2hex(random_bytes(4));
        $this->deploymentId = (string) Str::uuid7();
        $this->topologyFile = sys_get_temp_dir().'/flex-sched-topology-'.bin2hex(random_bytes(4)).'.json';
        $ctrlDbConfig = TestEnvironment::pgConnectionConfig('control');
        $this->app['config']->set('database.connections.control', ['search_path' => $this->controlSchema] + $ctrlDbConfig);
        $this->app->make('db')->purge('control');

        $root = dirname(__DIR__, 3);
        foreach ([
            $root.'/core/foundation/database/migrations/tenant/2026_10_01_010050_create_sys_audit_log.php',
            $root.'/core/foundation/database/migrations/tenant/2026_10_01_010120_create_sys_outbox_events.php',
            $root.'/core/scheduler/database/migrations/tenant',
        ] as $path) {
            self::assertSame(0, Artisan::call('migrate', ['--path' => $path, '--realpath' => true, '--force' => true]), Artisan::output());
        }

        /** @var object{cluster: string, db: string} $appIdentity */
        $appIdentity = DB::connection('pgsql')->selectOne('SELECT system_identifier::text AS cluster, current_database() AS db FROM pg_control_system()');
        /** @var object{cluster: string, db: string} $ctrlIdentity */
        $ctrlIdentity = DB::connection('control')->selectOne('SELECT system_identifier::text AS cluster, current_database() AS db FROM pg_control_system()');
        file_put_contents($this->topologyFile, json_encode([
            'deployment' => $this->deploymentId,
            'installation' => $this->installationId,
            'appDatabase' => $appIdentity->db,
            'appCluster' => $appIdentity->cluster,
            'appRecovery' => 'app-recovery-1',
            'controlDatabase' => $ctrlIdentity->db,
            'controlCluster' => $ctrlIdentity->cluster,
            'controlRecovery' => 'control-recovery-1',
        ], JSON_THROW_ON_ERROR));
        chmod($this->topologyFile, 0600);

        $this->app['config']->set('flex.scope.deployment_id', $this->deploymentId);
        $this->app['config']->set('flex.scope.control_connection', 'control');
        $this->app['config']->set('flexcms.installation_id', $this->installationId);
        $this->app['config']->set('flexcms.restore_epoch', self::EPOCH);
        $this->app['config']->set('flexcms.deployment.topology_path', $this->topologyFile);
        $this->app->instance(ConfiguredInstallation::class, new ConfiguredInstallation($this->installationId, restoreEpoch: self::EPOCH));
        $this->app->scoped(PhysicalBindingVerifier::class, SetupPhysicalBindingVerifier::class);

        DB::connection('control')->statement('DROP SCHEMA IF EXISTS '.$this->controlSchema.' CASCADE');
        DB::connection('control')->statement('CREATE SCHEMA '.$this->controlSchema);
        self::assertSame(0, Artisan::call('migrate', [
            '--database' => 'control',
            '--path' => $root.'/core/system/database/migrations/control/2026_12_15_000010_install_scp_control.php',
            '--realpath' => true,
            '--force' => true,
        ]), Artisan::output());
        $this->app->make(DatabaseScopeControl::class)->register(
            $this->installationId,
            new PhysicalBinding(
                deploymentId: $this->deploymentId,
                bindingId: (string) Str::uuid7(),
                bindingGeneration: 1,
                accountIncarnation: (string) Str::uuid7(),
                restoreEpoch: self::EPOCH,
                mode: 'open',
                controlRevision: 1,
            ),
        );
        $this->enterSite($this->siteId);
    }

    protected function tearDown(): void
    {
        if ($this->controlSchema !== '') {
            DB::connection('control')->statement('DROP SCHEMA IF EXISTS '.$this->controlSchema.' CASCADE');
        }
        if ($this->topologyFile !== '' && is_file($this->topologyFile)) {
            @unlink($this->topologyFile);
        }
        parent::tearDown();
    }

    public function test_schedule_registers_scheduler_and_media_sweeps_with_overlap_protection(): void
    {
        $events = $this->app->make(Schedule::class)->events();
        $byCommand = [];
        foreach ($events as $event) {
            $byCommand[(string) $event->command] = $event;
        }

        $find = static function (string $needle) use ($byCommand): ?ScheduledEvent {
            foreach ($byCommand as $cmd => $event) {
                if (str_contains($cmd, $needle)) {
                    return $event;
                }
            }

            return null;
        };

        $schedulerEvent = $find('flex:scheduler:sweep');
        self::assertNotNull($schedulerEvent, 'Expected flex:scheduler:sweep to be registered in Schedule.');
        self::assertSame('* * * * *', $schedulerEvent->expression);
        self::assertTrue($schedulerEvent->withoutOverlapping);

        $mediaEvent = $find('flex:media:sweep');
        self::assertNotNull($mediaEvent, 'Expected flex:media:sweep to be registered in Schedule.');
        self::assertSame('*/5 * * * *', $mediaEvent->expression);
        self::assertTrue($mediaEvent->withoutOverlapping);

        self::assertNotNull($find('flex:events:work --once'));
        self::assertNotNull($find('flex:approvals:expire'));
    }

    public function test_null_sweep_cron_registers_no_schedule_entries(): void
    {
        $this->app['config']->set('flex-scheduler.sweep_cron', null);
        $this->app['config']->set('flex-media.sweep_cron', null);
        $this->app->forgetInstance(SchedulerOptions::class);
        $this->app->forgetInstance(MediaOptions::class);
        $this->app->forgetInstance(Schedule::class);

        $fresh = new Schedule;
        (new SchedulerServiceProvider($this->app))->boot();
        (new MediaServiceProvider($this->app))->boot();
        $this->app->instance(Schedule::class, $fresh);

        $commands = array_map(static fn (ScheduledEvent $e): string => (string) $e->command, $this->app->make(Schedule::class)->events());
        self::assertSame([], array_filter($commands, static fn (string $c): bool => str_contains($c, 'flex:scheduler:sweep')));
        self::assertSame([], array_filter($commands, static fn (string $c): bool => str_contains($c, 'flex:media:sweep')));
    }

    public function test_invalid_sweep_cron_fails_closed(): void
    {
        try {
            SchedulerOptions::fromArray(['sweep_cron' => 'not a cron']);
            self::fail('Expected InvalidConfiguration for invalid flex-scheduler.sweep_cron.');
        } catch (InvalidConfiguration $e) {
            self::assertNotSame('', $e->getMessage());
        }

        try {
            (new ConfigCompiler)->compile(
                [new MediaConfigSection],
                ['flex-media' => ['allowed_mime_types' => ['image/png'], 'sweep_cron' => 'bad']],
                new CompileContext('testing', '', [], null, allowUnsafe: false),
            );
            self::fail('Expected InvalidConfiguration for invalid flex-media.sweep_cron.');
        } catch (InvalidConfiguration $e) {
            self::assertNotSame('', $e->getMessage());
        }
    }

    public function test_due_wakeup_executes_once_across_repeated_sweeps_and_write_barrier_blocks_sweeps(): void
    {
        $staff = $this->createStaff();
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($staff, $this->siteId);
        $ctx = $this->app->make(ExecutionContext::class);
        $runner = $this->app->make(ExecutionContextRunner::class);
        $workAuth = $this->app->make(WorkAuthentication::class);
        $fireAt = new DateTimeImmutable('now -1 minute', new DateTimeZone('UTC'));

        $runner->run($ctx, new Purpose('test:schedule-wakeup'), function () use ($workAuth, $staff, $fireAt): void {
            $workAuth->run($staff, function () use ($fireAt): void {
                $tenant = $this->app->make(TenantContextResolver::class)->current();
                $scope = $this->app->make(DataScopeFactory::class)->forCurrentPrincipal($tenant);
                $this->app->make(WorkScopeRunner::class)->run($scope, function () use ($scope, $fireAt, $tenant): void {
                    $this->app->make(WakeupScheduler::class)->schedule(new WakeupRequest(
                        scope: $scope,
                        kind: 'test.schedule_ping',
                        handlerVersion: '1',
                        requestKey: 'sched-'.Str::uuid7(),
                        fireAt: $fireAt,
                        window: null,
                        payload: new JsonDocument('{"ok":true}'),
                    ));

                    $first = $this->app->make(DueWakeupSweeper::class)->sweep($tenant, 10);
                    $second = $this->app->make(DueWakeupSweeper::class)->sweep($tenant, 10);
                    self::assertSame(1, $first->claimed);
                    self::assertSame(1, $first->completed);
                    self::assertSame(0, $second->claimed);
                    self::assertSame(1, self::$wakeupHits);
                });
            });
        });

        // WriteBarrier must block direct sweep commands when closed.
        $barrierFile = sys_get_temp_dir().'/flex-sched-barrier-'.bin2hex(random_bytes(4));
        file_put_contents($barrierFile, 'paused');
        $this->app->instance(WriteBarrier::class, new WriteBarrier(configuredBarrierFile: $barrierFile));
        try {
            foreach (['flex:scheduler:sweep', 'flex:media:sweep'] as $cmd) {
                try {
                    Artisan::call($cmd);
                    self::fail("Expected WriteBarrier to block {$cmd}.");
                } catch (RuntimeException $e) {
                    self::assertNotSame('', $e->getMessage());
                }
            }
        } finally {
            @unlink($barrierFile);
        }
    }

    public static function recordHit(): void
    {
        self::$wakeupHits++;
    }
}

final class RecordingWakeupHandler implements DueWakeupHandler
{
    public function handle(WakeupDelivery $delivery): void
    {
        BackgroundScheduleTest::recordHit();
    }
}
