<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Foundation\Audit\Contracts\AuditLogger;
use Flex\Foundation\Audit\Data\AuditEntry;
use Flex\Foundation\Audit\Enums\ActorType;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Foundation\Context\Contracts\TenancyManager;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Contracts\WorkScopeDirectory;
use Flex\Foundation\Context\Contracts\WorkScopeRunner;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Foundation\Context\Exceptions\CentralContextException;
use Flex\Foundation\Context\Exceptions\ScopeContextMismatch;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ExecutionContextRunner;
use Flex\Foundation\Context\ExecutionContextTenantResolver;
use Flex\Foundation\Context\Laravel\DatabaseScopeControl;
use Flex\Foundation\Context\Laravel\WorkAuthentication;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Foundation\Scheduling\Contracts\DueWakeupHandler;
use Flex\Foundation\Scheduling\Contracts\DueWakeupSweeper;
use Flex\Foundation\Scheduling\Contracts\WakeupScheduler;
use Flex\Foundation\Scheduling\Data\WakeupDelivery;
use Flex\Foundation\Scheduling\Data\WakeupHandlerDefinition;
use Flex\Foundation\Scheduling\Data\WakeupIdentity;
use Flex\Foundation\Scheduling\Data\WakeupRequest;
use Flex\Foundation\Settings\CascadeSettingsStore;
use Flex\Notifications\Delivery\Data\RecipientReference;
use Flex\Notifications\Inbox\Contracts\NotificationCenter;
use Flex\Notifications\Inbox\Contracts\NotificationPolicy;
use Flex\Notifications\Inbox\Data\InboxQuery;
use Flex\Notifications\Inbox\Data\NotificationAction;
use Flex\Notifications\Inbox\Data\NotificationContext;
use Flex\Notifications\Inbox\Data\NotificationInput;
use Flex\Notifications\Inbox\Data\NotificationSubject;
use Flex\Scheduler\Internal\WakeupHandlerRegistry;
use Flex\Setup\SetupPhysicalBindingVerifier;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tenant\Data\Context\Purpose;
use Tenant\Enums\IsolationMode;
use Tests\Support\AssembledAppTestCase;
use Tests\Support\TestEnvironment;

/**
 * End-to-end T-02 verification on the assembled application with real PostgreSQL 17:
 * TenantContextResolver reads ContextStateHolder (tenant as account, site as workspace),
 * fails closed when unbound (except explicit unscoped console frames), and isolates
 * notifications, settings, and scheduled wakeups between sites.
 */
final class AmbientContextIsolationTest extends AssembledAppTestCase
{
    private const string EPOCH = '2222222222222222222222222222222222222222222222222222222222222222';

    private string $tempDir = '';

    private string $topologyFile = '';

    private string $controlSchema = '';

    private string $deploymentId = '';

    private string $siteBId = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $root = dirname(__DIR__, 3);
        if (! is_file($root.'/bootstrap/cache/modules.php')) {
            $process = new Process([PHP_BINARY, $root.'/artisan', 'modules:compile'], $root);
            $process->setTimeout(60);
            $process->run();
            self::assertTrue($process->isSuccessful(), "modules:compile failed:\n".$process->getOutput()."\n".$process->getErrorOutput());
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $root = dirname(__DIR__, 3);
        $this->controlSchema = 'assembled_ctx_ctrl_'.bin2hex(random_bytes(4));
        $this->deploymentId = (string) Str::uuid7();
        $this->siteBId = $this->createSite('secondary');
        DB::table('site_sites')->whereIn('site_id', [$this->siteId, $this->siteBId])->update([
            'account_id' => $this->installationId,
        ]);

        $this->tempDir = sys_get_temp_dir().'/flex-ctx-isolation-'.bin2hex(random_bytes(6));
        $this->topologyFile = $this->tempDir.'/topology.json';
        mkdir($this->tempDir, 0700, true);

        $ctrlDbConfig = TestEnvironment::pgConnectionConfig('control');
        $this->app['config']->set('database.connections.control', ['search_path' => $this->controlSchema] + $ctrlDbConfig);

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
        $this->app['config']->set('flex-operations.schema.tenant.database', $appIdentity->db);
        $this->app['config']->set('flex-operations.schema.budget.database', $ctrlIdentity->db);
        $this->app['config']->set('flexcms.installation_id', $this->installationId);
        $this->app['config']->set('flexcms.restore_epoch', self::EPOCH);
        $this->app['config']->set('flexcms.deployment.topology_path', $this->topologyFile);
        $this->app['config']->set('flexcms.profile', 'cms');
        $this->app->instance(ConfiguredInstallation::class, new ConfiguredInstallation($this->installationId, restoreEpoch: self::EPOCH));
        $this->app->scoped(PhysicalBindingVerifier::class, SetupPhysicalBindingVerifier::class);

        // Register a minimal host NotificationPolicy SPI (real NotificationCenter/DeliveryStore/Scope stay untouched).
        $this->app->singleton(NotificationPolicy::class, static fn (): NotificationPolicy => new class implements NotificationPolicy
        {
            public function allows(NotificationContext $context, NotificationAction $action, NotificationSubject $subject): bool
            {
                return $context->actorId !== null
                    && $context->actorId === $subject->recipient->id
                    && $context->actorKind === $subject->recipient->kind;
            }
        });

        // Register a test wakeup handler definition via the real WakeupHandlerDefinition tag.
        $handlerClass = new class implements DueWakeupHandler
        {
            public function handle(WakeupDelivery $delivery): void {}
        }::class;
        $this->app->singleton('test.ambient_wakeup_definition', static fn (): WakeupHandlerDefinition => new WakeupHandlerDefinition(
            kind: 'test.site_ping',
            version: '1',
            handler: $handlerClass,
        ));
        $this->app->tag('test.ambient_wakeup_definition', WakeupHandlerDefinition::TAG);
        $this->app->forgetInstance(WakeupHandlerRegistry::class);

        // Prepare isolated control schema.
        DB::connection('control')->statement('DROP SCHEMA IF EXISTS '.$this->controlSchema.' CASCADE');
        DB::connection('control')->statement('CREATE SCHEMA '.$this->controlSchema);
        self::assertSame(0, Artisan::call('migrate', [
            '--database' => 'control',
            '--path' => $root.'/core/system/database/migrations/control/2026_12_15_000010_install_scp_control.php',
            '--realpath' => true,
            '--force' => true,
        ]), Artisan::output());

        // Migrate real tenant tables for settings, notifications, scheduler, system marker, and Packman modules.
        foreach ([
            'core/foundation/database/migrations/tenant',
            'core/notifications/database/migrations/tenant',
            'core/scheduler/database/migrations/tenant',
            'core/system/database/migrations/tenant',
            'extra/vendors/packman/packages/modules/database/migrations/tenant',
        ] as $path) {
            self::assertSame(0, Artisan::call('migrate', [
                '--path' => $root.'/'.$path,
                '--realpath' => true,
                '--force' => true,
            ]), Artisan::output());
        }

        $bindingId = (string) Str::uuid7();
        $accountIncarnation = (string) Str::uuid7();
        $this->app->make(DatabaseScopeControl::class)->register(
            $this->installationId,
            new PhysicalBinding(
                deploymentId: $this->deploymentId,
                bindingId: $bindingId,
                bindingGeneration: 1,
                accountIncarnation: $accountIncarnation,
                restoreEpoch: self::EPOCH,
                mode: 'open',
                controlRevision: 1,
            ),
        );

        DB::table('sys_installations')->insert([
            'installation_id' => $this->installationId,
            'edition' => 'cms',
            'activation_id' => (string) Str::uuid7(),
            'deployment_id' => $this->deploymentId,
            'account_id' => $this->installationId,
            'binding_id' => $bindingId,
            'binding_generation' => 1,
            'account_incarnation' => $accountIncarnation,
            'restore_epoch' => self::EPOCH,
            'desired_release' => 'r1',
            'active_release' => 'r1',
            'stage' => 'ready',
            'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->controlSchema !== '') {
            DB::connection('control')->statement('DROP SCHEMA IF EXISTS '.$this->controlSchema.' CASCADE');
        }
        if ($this->tempDir !== '') {
            (new Filesystem)->deleteDirectory($this->tempDir);
        }
        parent::tearDown();
    }

    public function test_resolver_fails_closed_when_unbound(): void
    {
        $resolver = $this->app->make(TenantContextResolver::class);
        $tenancy = $this->app->make(TenancyManager::class);

        self::assertInstanceOf(ExecutionContextTenantResolver::class, $resolver);
        self::assertNull($tenancy->context());
        self::assertFalse($tenancy->initialized());

        $this->expectException(CentralContextException::class);
        $resolver->current();
    }

    public function test_explicit_unscoped_console_frame_resolves_account_and_restores_fail_closed(): void
    {
        $resolver = $this->app->make(ExecutionContextTenantResolver::class);
        $account = new AccountRef($this->installationId, 'boxed', 'active', [], []);

        $resolved = $resolver->runUnscopedConsole($account, function () use ($resolver): array {
            $ctx = $resolver->current();
            $siteCtx = $this->siteContext($this->siteId);

            $inner = $this->app->make(ExecutionContextRunner::class)->run(
                $siteCtx,
                new Purpose('test:override'),
                static fn (): array => [
                    'account' => $resolver->current()->account->id,
                    'workspace' => $resolver->current()->workspace?->id,
                    'type' => $resolver->current()->workspace?->type,
                ],
            );

            return [
                'outer_account' => $ctx->account->id,
                'outer_workspace' => $ctx->workspace,
                'outer_boxed' => $ctx->isBoxed(),
                'inner' => $inner,
            ];
        });

        self::assertSame($this->installationId, $resolved['outer_account']);
        self::assertNull($resolved['outer_workspace']);
        self::assertTrue($resolved['outer_boxed']);
        self::assertSame([
            'account' => $this->installationId,
            'workspace' => $this->siteId,
            'type' => 'site',
        ], $resolved['inner']);

        $this->expectException(CentralContextException::class);
        $resolver->current();
    }

    public function test_notification_setting_and_wakeup_written_on_site_a_are_not_visible_on_site_b(): void
    {
        $staff = $this->createStaff();
        $runner = $this->app->make(ExecutionContextRunner::class);
        $workAuth = $this->app->make(WorkAuthentication::class);
        $ctxA = $this->siteContext($this->siteId);
        $ctxB = $this->siteContext($this->siteBId);
        $fireAt = new DateTimeImmutable('+10 minutes', new DateTimeZone('UTC'));

        $runner->run($ctxA, new Purpose('test:site-a'), function () use ($workAuth, $staff, $ctxA, $fireAt): void {
            $workAuth->run($staff, function () use ($staff, $ctxA, $fireAt): void {
                $tenantA = $this->app->make(TenantContextResolver::class)->current();
                self::assertSame($this->installationId, $tenantA->account->id);
                self::assertSame($this->siteId, $tenantA->workspace?->id);
                self::assertSame('site', $tenantA->workspace->type);
                self::assertTrue($tenantA->isBoxed());

                $scopeA = $this->app->make(DataScopeFactory::class)->forCurrentPrincipal($tenantA);
                self::assertSame($this->installationId, $scopeA->accountId);
                self::assertSame($this->siteId, $scopeA->workspaceId);

                $this->app->make(WorkScopeRunner::class)->run($scopeA, function () use ($tenantA, $scopeA, $staff, $ctxA, $fireAt): void {
                    $notifContext = new NotificationContext(
                        tenant: $tenantA,
                        actorKind: $staff->principalType()->value,
                        actorId: $staff->principalId(),
                    );
                    $this->app->make(NotificationCenter::class)->notify($notifContext, new NotificationInput(
                        requestKey: 'site-a-only-1',
                        eventType: 'cms.test.ping',
                        recipient: new RecipientReference($staff->principalType()->value, $staff->principalId()),
                        templateKey: 'cms.test.ping',
                        payload: new JsonDocument('{"site":"a"}'),
                        related: null,
                        channels: ['in_app'],
                        source: 'cms.test',
                    ));

                    $inboxA = $this->app->make(NotificationCenter::class)->inbox($notifContext, new InboxQuery(null, 10));
                    self::assertCount(1, $inboxA->items);
                    self::assertSame(1, $this->app->make(NotificationCenter::class)->unreadCount($notifContext)->count);

                    $this->app->make(CascadeSettingsStore::class)->put(
                        scopeType: 'site',
                        tenantId: $ctxA->tenantId,
                        scopeId: $ctxA->scope->scopeId,
                        namespace: 'cms.site',
                        settingKey: 'banner',
                        value: 'site-a-only',
                    );
                    self::assertSame('site-a-only', $this->app->make(CascadeSettingsStore::class)->get(
                        namespace: 'cms.site',
                        settingKey: 'banner',
                        tenantId: $ctxA->tenantId,
                        scopeId: $ctxA->scope->scopeId,
                    ));

                    $scheduled = $this->app->make(WakeupScheduler::class)->schedule(new WakeupRequest(
                        scope: $scopeA,
                        kind: 'test.site_ping',
                        handlerVersion: '1',
                        requestKey: 'site-a-wakeup-1',
                        fireAt: $fireAt,
                        window: null,
                        payload: new JsonDocument('{"site":"a"}'),
                    ));
                    self::assertSame('created', $scheduled->status);
                    self::assertNotNull($this->app->make(DueWakeupSweeper::class)->nextDue($tenantA));
                });
            });
        });

        $runner->run($ctxB, new Purpose('test:site-b'), function () use ($workAuth, $staff, $ctxB): void {
            $workAuth->run($staff, function () use ($staff, $ctxB): void {
                $tenantB = $this->app->make(TenantContextResolver::class)->current();
                self::assertSame($this->installationId, $tenantB->account->id);
                self::assertSame($this->siteBId, $tenantB->workspace?->id);
                self::assertSame('site', $tenantB->workspace->type);
                self::assertTrue($tenantB->isBoxed());

                $scopeB = $this->app->make(DataScopeFactory::class)->forCurrentPrincipal($tenantB);
                self::assertSame($this->installationId, $scopeB->accountId);
                self::assertSame($this->siteBId, $scopeB->workspaceId);

                $this->app->make(WorkScopeRunner::class)->run($scopeB, function () use ($tenantB, $scopeB, $staff, $ctxB): void {
                    $notifContext = new NotificationContext(
                        tenant: $tenantB,
                        actorKind: $staff->principalType()->value,
                        actorId: $staff->principalId(),
                    );
                    $inboxB = $this->app->make(NotificationCenter::class)->inbox($notifContext, new InboxQuery(null, 10));
                    self::assertSame([], $inboxB->items);
                    self::assertSame(0, $this->app->make(NotificationCenter::class)->unreadCount($notifContext)->count);

                    self::assertNull($this->app->make(CascadeSettingsStore::class)->get(
                        namespace: 'cms.site',
                        settingKey: 'banner',
                        tenantId: $ctxB->tenantId,
                        scopeId: $ctxB->scope->scopeId,
                    ));

                    self::assertNull($this->app->make(DueWakeupSweeper::class)->nextDue($tenantB));
                    $cancelled = $this->app->make(WakeupScheduler::class)->cancel(
                        $scopeB,
                        new WakeupIdentity('test.site_ping', 'site-a-wakeup-1'),
                    );
                    self::assertSame('not-found', $cancelled->status);
                });
            });
        });
    }

    private function siteContext(string $siteId): ExecutionContext
    {
        return new ExecutionContext(
            installationId: $this->installationId,
            tenantId: $this->installationId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($this->installationId, 'site', $siteId),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: self::EPOCH,
            appId: ExecutionContext::defaultAppIdForInstallation($this->installationId),
        );
    }

    public function test_queued_audit_entry_runs_for_site_and_restores_context_and_directory_fails_closed(): void
    {
        $staff = $this->createStaff();
        $runner = $this->app->make(ExecutionContextRunner::class);
        $workAuth = $this->app->make(WorkAuthentication::class);
        $holder = $this->app->make(ContextStateHolder::class);
        $ctxA = $this->siteContext($this->siteId);

        $runner->run($ctxA, new Purpose('test:audit-sync'), function () use ($workAuth, $staff, $holder, $ctxA): void {
            $workAuth->run($staff, function () use ($staff, $holder, $ctxA): void {
                $this->app->make(AuditLogger::class)->record(new AuditEntry(
                    action: 'cms.test.audit',
                    actorType: ActorType::User,
                    actorId: $staff->principalId(),
                    entityType: 'cms.page',
                    entityId: (string) Str::uuid7(),
                ));

                $after = $holder->require();
                self::assertTrue($ctxA->equals($after));
            });
        });

        $row = DB::table('sys_audit_log')->where('action', 'cms.test.audit')->first();
        self::assertNotNull($row);
        self::assertSame($this->siteId, $row->workspace_id);

        // SiteWorkScopeDirectory must fail closed for unknown and inactive sites.
        $inactiveSite = $this->createSite('inactive');
        DB::table('site_sites')->where('site_id', $inactiveSite)->update([
            'account_id' => $this->installationId,
            'is_active' => false,
        ]);

        $runner->run($ctxA, new Purpose('test:directory'), function () use ($inactiveSite): void {
            $directory = $this->app->make(WorkScopeDirectory::class);
            self::assertSame($this->siteBId, $directory->workspace($this->siteBId)->id);

            foreach ([(string) Str::uuid7(), $inactiveSite] as $deniedSiteId) {
                try {
                    $directory->workspace($deniedSiteId);
                    self::fail("Expected ScopeContextMismatch for site {$deniedSiteId}");
                } catch (ScopeContextMismatch) {
                    // Expected fail-closed rejection.
                }
            }
        });
    }
}
