<?php

declare(strict_types=1);

namespace Tests\Feature\Publication;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Access\Laravel\AgentPrincipalIdentity;
use Flex\Access\Principal as AccessPrincipal;
use Flex\Content\Documents\DocumentManager;
use Flex\Content\Documents\NewDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Contracts\WorkScopeRunner;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\Laravel\DatabaseScopeControl;
use Flex\Foundation\Context\Laravel\WorkAuthentication;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Foundation\Scheduling\Data\WakeupDelivery;
use Flex\Foundation\Scheduling\Data\WakeupRequest;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Identity\Models\StaffUser;
use Flex\Identity\Tokens\AgentTokenStore;
use Flex\Publication\Data\ChangeSet;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Operations\ScheduleReleaseOperation;
use Flex\Publication\PublicationManager;
use Flex\Publication\Scheduling\ScheduledReleaseHandler;
use Flex\Publication\Scheduling\ScheduledReleasePlanner;
use Flex\Setup\SetupPhysicalBindingVerifier;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AssembledAppTestCase;
use Tests\Support\CompilesCmsBlocks;
use Tests\Support\SeedDocuments;
use Tests\Support\TestEnvironment;

final class ScheduledReleaseFlowTest extends AssembledAppTestCase
{
    use CompilesCmsBlocks;

    private const string EPOCH = '0000000000000000000000000000000000000000000000000000000000000000';

    private string $directory = '';

    private string $controlSchema = '';

    private string $deploymentId = '';

    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(__DIR__, 3);
        $this->controlSchema = 'sched_pub_ctrl_'.bin2hex(random_bytes(4));
        $this->deploymentId = (string) Str::uuid7();
        $this->directory = sys_get_temp_dir().'/flex-sched-pub-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0700, true);

        DB::table('site_sites')->where('site_id', $this->siteId)->update([
            'account_id' => $this->installationId,
        ]);

        $ctrlDbConfig = TestEnvironment::pgConnectionConfig('control');
        $this->app['config']->set('database.connections.control', ['search_path' => $this->controlSchema] + $ctrlDbConfig);

        /** @var object{cluster: string, db: string} $appIdentity */
        $appIdentity = DB::connection('pgsql')->selectOne('SELECT system_identifier::text AS cluster, current_database() AS db FROM pg_control_system()');
        /** @var object{cluster: string, db: string} $ctrlIdentity */
        $ctrlIdentity = DB::connection('control')->selectOne('SELECT system_identifier::text AS cluster, current_database() AS db FROM pg_control_system()');

        $topologyFile = $this->directory.'/topology.json';
        file_put_contents($topologyFile, json_encode([
            'deployment' => $this->deploymentId,
            'installation' => $this->installationId,
            'appDatabase' => $appIdentity->db,
            'appCluster' => $appIdentity->cluster,
            'appRecovery' => 'app-recovery-1',
            'controlDatabase' => $ctrlIdentity->db,
            'controlCluster' => $ctrlIdentity->cluster,
            'controlRecovery' => 'control-recovery-1',
        ], JSON_THROW_ON_ERROR));
        chmod($topologyFile, 0600);

        $this->app['config']->set('flex.scope.deployment_id', $this->deploymentId);
        $this->app['config']->set('flex.scope.control_connection', 'control');
        $this->app['config']->set('flex-operations.schema.tenant.database', $appIdentity->db);
        $this->app['config']->set('flex-operations.schema.budget.database', $ctrlIdentity->db);
        $this->app['config']->set('flexcms.installation_id', $this->installationId);
        $this->app['config']->set('flexcms.restore_epoch', self::EPOCH);
        $this->app['config']->set('flexcms.deployment.topology_path', $topologyFile);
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

        foreach ([
            $root.'/core/foundation/database/migrations/tenant/2026_10_01_010050_create_sys_audit_log.php',
            $root.'/core/foundation/database/migrations/tenant/2026_10_01_010120_create_sys_outbox_events.php',
            $root.'/core/scheduler/database/migrations/tenant',
            $root.'/packages/content/database/migrations/tenant',
            $root.'/packages/publication/database/migrations/tenant',
        ] as $migrationPath) {
            self::assertSame(0, Artisan::call('migrate', ['--path' => $migrationPath, '--realpath' => true, '--force' => true]), Artisan::output());
        }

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

        $this->compileCmsBlocks($this->directory);

        DB::table('site_bindings')->insert([
            'installation_id' => $this->installationId,
            'binding_id' => (string) Str::uuid7(),
            'site_id' => $this->siteId,
            'host' => 'main.example.test',
            'path_prefix' => '/',
            'locale' => 'ru',
            'is_canonical' => true,
            'is_active' => true,
            'created_at' => now(),
        ]);
        $this->enterSite($this->siteId);
    }

    protected function tearDown(): void
    {
        if ($this->controlSchema !== '') {
            DB::connection('control')->statement('DROP SCHEMA IF EXISTS '.$this->controlSchema.' CASCADE');
        }
        (new Filesystem)->deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_schedule_publish_in_site_timezone_stores_utc_and_sweep_makes_page_live(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $page = $this->createSealedPage($scope, 'sched-home', 'Запланированная');

        $moscow = new DateTimeZone('Europe/Moscow');
        $moscowTime = new DateTimeImmutable('now', $moscow)->modify('-2 minutes');
        $expectedUtc = $moscowTime->setTimezone(new DateTimeZone('UTC'));

        $result = $this->runAsStaff($staff, function () use ($scope, $staff, $moscowTime, $page): array {
            return $this->app->make(ScheduleReleaseOperation::class)->handle(
                ctx: $scope,
                actor: $staff,
                at: $moscowTime->format('Y-m-d\TH:i:s'),
                documentId: $page,
                timezone: 'Europe/Moscow',
            );
        });

        self::assertSame('created', $result['status']);
        self::assertSame($expectedUtc->format('c'), $result['fireAt']);

        $row = DB::table('sys_wakeup_requests')->where('id', $result['id'])->first();
        self::assertNotNull($row);
        self::assertIsString($row->fire_at);
        $storedFireAt = new DateTimeImmutable($row->fire_at, new DateTimeZone('UTC'))->setTimezone(new DateTimeZone('UTC'));
        self::assertSame($expectedUtc->format('Y-m-d H:i:s'), $storedFireAt->format('Y-m-d H:i:s'));

        $listed = $this->runAsStaff($staff, fn (): array => $this->app->make(ScheduledReleasePlanner::class)->listScheduled($scope));
        self::assertCount(1, $listed);
        self::assertSame($result['requestKey'], $listed[0]->requestKey);

        $this->runAsStaff($staff, function (): void {
            self::assertSame(0, Artisan::call('flex:scheduler:sweep'), Artisan::output());
        });

        $this->get('https://main.example.test/sched-home')->assertOk();

        $afterSweep = $this->runAsStaff($staff, fn (): array => $this->app->make(ScheduledReleasePlanner::class)->listScheduled($scope));
        self::assertSame([], $afterSweep);
    }

    public function test_schedule_unpublish_removes_page_after_sweep(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $keep = $this->createSealedPage($scope, 'keep', 'Остаётся');
        $drop = $this->createSealedPage($scope, 'drop', 'Снимается');

        $this->runAsStaff($staff, fn () => $this->app->make(PublicationManager::class)->publishChanges(
            $scope,
            $staff,
            new ChangeSet(null, [$keep => ['ru' => 1], $drop => ['ru' => 1]], release: 'r1', canonicalDomain: 'main.example.test'),
            'seed-unpub',
        ));
        $this->get('https://main.example.test/drop')->assertOk();

        $past = new DateTimeImmutable('-1 minute', new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $result = $this->runAsStaff($staff, fn (): array => $this->app->make(ScheduleReleaseOperation::class)->handle(
            ctx: $scope,
            actor: $staff,
            at: $past,
            documentId: $drop,
            withdraw: true,
        ));
        self::assertSame('created', $result['status']);
        self::assertSame(ScheduledReleaseHandler::KIND_UNPUBLISH, $result['kind']);

        $this->runAsStaff($staff, function (): void {
            self::assertSame(0, Artisan::call('flex:scheduler:sweep'), Artisan::output());
        });

        $this->get('https://main.example.test/keep')->assertOk();
        $this->get('https://main.example.test/drop')->assertNotFound();
    }

    public function test_theme_change_after_planning_is_preserved_and_replay_is_idempotent(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $initial = $this->createSealedPage($scope, 'init-theme', 'Начальная');
        $later = $this->createSealedPage($scope, 'later-theme', 'Позднее');
        $manager = $this->app->make(PublicationManager::class);
        $this->runAsStaff($staff, fn () => $manager->publishChanges(
            $scope,
            $staff,
            new ChangeSet(null, [$initial => ['ru' => 1]], theme: 'agency', release: 'r1', canonicalDomain: 'main.example.test'),
            'init-theme',
        ));

        // Schedule without explicit theme so active theme at execution time is kept.
        $past = new DateTimeImmutable('-1 minute', new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $scheduled = $this->runAsStaff($staff, fn (): array => $this->app->make(ScheduleReleaseOperation::class)->handle(
            ctx: $scope,
            actor: $staff,
            at: $past,
            documentId: $later,
        ));

        // Change theme after planning.
        $this->runAsStaff($staff, fn () => $manager->publishChanges(
            $scope,
            $staff,
            new ChangeSet(1, [$initial => ['ru' => 1]], theme: 'showcase', release: 'r1', canonicalDomain: 'main.example.test'),
            'switch-theme',
        ));

        $this->runAsStaff($staff, function (): void {
            self::assertSame(0, Artisan::call('flex:scheduler:sweep'), Artisan::output());
        });

        $manifest = $manager->loadManifest($scope);
        self::assertSame('showcase', $manifest?->theme);
        self::assertSame(3, $manifest->releaseNo);
        $this->get('https://main.example.test/later-theme')->assertOk();

        // Replay the same delivery idempotently: releaseNo must stay 3.
        $this->app->make(ScheduledReleaseHandler::class)->handle(new WakeupDelivery(
            request: new WakeupRequest(
                scope: new DataScope($scope->installationId, $scope->tenantId, $this->siteId, 'b', 1, '1', $scope->restoreEpoch, 'user', $staff->id),
                kind: ScheduledReleaseHandler::KIND_PUBLISH,
                handlerVersion: ScheduledReleaseHandler::HANDLER_VERSION,
                requestKey: (string) $scheduled['requestKey'],
                fireAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                window: null,
                payload: new JsonDocument(json_encode([
                    'context' => $scope->toScalarProjection(),
                    'actorId' => $staff->id,
                    'documentId' => $later,
                ], JSON_THROW_ON_ERROR)),
            ),
            context: new TenantContext(new AccountRef($scope->tenantId, '1', 'active', [], []), boxed: true),
            generation: 1,
            attempt: 2,
            idempotencyKey: 'replay-key',
        ));
        self::assertSame(3, $manager->loadManifest($scope)?->releaseNo);
    }

    public function test_revoked_staff_fails_closed_at_execution_time(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $page = $this->createSealedPage($scope, 'revoked-page', 'Запрещено');

        $past = new DateTimeImmutable('-1 minute', new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $this->runAsStaff($staff, fn (): array => $this->app->make(ScheduleReleaseOperation::class)->handle(
            ctx: $scope,
            actor: $staff,
            at: $past,
            documentId: $page,
        ));

        DB::table('users')->where('id', $staff->id)->update(['is_active' => false]);

        $this->runAsStaff($staff, function (): void {
            self::assertSame(0, Artisan::call('flex:scheduler:sweep'), Artisan::output());
        });

        self::assertNull($this->app->make(PublicationManager::class)->loadManifest($scope));
        $this->get('https://main.example.test/revoked-page')->assertNotFound();
    }

    public function test_cancel_by_request_key_prevents_execution(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $page = $this->createSealedPage($scope, 'cancelled-page', 'Отменена');

        $past = new DateTimeImmutable('-1 minute', new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $scheduled = $this->runAsStaff($staff, fn (): array => $this->app->make(ScheduleReleaseOperation::class)->handle(
            ctx: $scope,
            actor: $staff,
            at: $past,
            documentId: $page,
        ));

        $cancelled = $this->runAsStaff($staff, fn (): array => $this->app->make(ScheduleReleaseOperation::class)->handle(
            ctx: $scope,
            actor: $staff,
            cancelRequestKey: (string) $scheduled['requestKey'],
        ));
        self::assertSame('cancelled', $cancelled['status']);

        $listed = $this->runAsStaff($staff, fn (): array => $this->app->make(ScheduledReleasePlanner::class)->listScheduled($scope));
        self::assertSame([], $listed);

        $this->runAsStaff($staff, function (): void {
            self::assertSame(0, Artisan::call('flex:scheduler:sweep'), Artisan::output());
        });

        self::assertNull($this->app->make(PublicationManager::class)->loadManifest($scope));
        $this->get('https://main.example.test/cancelled-page')->assertNotFound();
    }

    public function test_ai_agent_and_withdraw_without_document_id_are_rejected(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();

        // Direct AI agent call rejected with 403 ai_action_forbidden (both raw and wrapped identities).
        $ai = AccessPrincipal::aiAgent('bot-1', $staff->id, $scope->tenantId);
        foreach ([$ai, new AgentPrincipalIdentity($ai)] as $agentActor) {
            try {
                $this->app->make(ScheduleReleaseOperation::class)->handle(
                    ctx: $scope,
                    actor: $agentActor,
                    at: '2027-01-03T10:00:00Z',
                );
                self::fail('AI agent must be blocked from scheduling releases.');
            } catch (PublicationException $e) {
                self::assertSame(403, $e->httpStatus);
                self::assertSame('ai_action_forbidden', $e->errorCode);
            }
        }

        // MCP endpoint blocks AI agent with 403 ai_action_forbidden.
        $issued = $this->app->make(AgentTokenStore::class)->issue($this->installationId, $staff, 'sched-bot', 'Scheduler Bot');
        $mcpResponse = $this->postJson('https://main.example.test/mcp/v1', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => ScheduleReleaseOperation::OPERATION_ID, 'arguments' => ['at' => '2027-01-03T10:00:00Z']],
        ], [
            'Authorization' => 'Bearer '.$issued->plainTextToken,
        ]);
        $mcpResponse->assertStatus(403)->assertJson(['code' => 'ai_action_forbidden']);

        // withdraw: true without documentId fails with 422.
        try {
            $this->runAsStaff($staff, fn (): array => $this->app->make(ScheduleReleaseOperation::class)->handle(
                ctx: $scope,
                actor: $staff,
                at: '2027-01-03T10:00:00Z',
                withdraw: true,
            ));
            self::fail('Withdraw without documentId must be rejected.');
        } catch (PublicationException $e) {
            self::assertSame(422, $e->httpStatus);
            self::assertSame('document_id_required', $e->errorCode);
        }
    }

    public function test_strict_datetime_dst_validation_and_unambiguous_request_keys(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $op = $this->app->make(ScheduleReleaseOperation::class);

        // Impossible calendar date and DST spring-forward gap must fail with 422 invalid_schedule_time.
        foreach ([['2027-02-30T10:00:00', 'UTC'], ['2027-03-28T02:30:00', 'Europe/Berlin']] as [$dt, $tz]) {
            try {
                $this->runAsStaff($staff, fn (): array => $op->handle($scope, $staff, at: $dt, timezone: $tz));
                self::fail("Expected invalid_schedule_time for {$dt} ({$tz}).");
            } catch (PublicationException $e) {
                self::assertSame(422, $e->httpStatus);
                self::assertSame('invalid_schedule_time', $e->errorCode);
            }
        }

        // Ambiguous autumn DST wall-clock time without explicit offset must fail with 422 ambiguous_schedule_time.
        try {
            $this->runAsStaff($staff, fn (): array => $op->handle($scope, $staff, at: '2027-10-31T02:30:00', timezone: 'Europe/Berlin'));
            self::fail('Expected ambiguous_schedule_time for autumn DST overlap.');
        } catch (PublicationException $e) {
            self::assertSame(422, $e->httpStatus);
            self::assertSame('ambiguous_schedule_time', $e->errorCode);
        }

        // Handle "all" must not collide with site-wide publish, and long handles must not truncate timestamps.
        $siteWide = $this->runAsStaff($staff, fn (): array => $op->handle($scope, $staff, at: '2027-06-01T10:00:00Z'));
        $docAll = $this->runAsStaff($staff, fn (): array => $op->handle($scope, $staff, at: '2027-06-01T10:00:00Z', documentId: 'all'));
        self::assertNotSame($siteWide['requestKey'], $docAll['requestKey']);

        $longHandle = str_repeat('a', 96);
        $first = $this->runAsStaff($staff, fn (): array => $op->handle($scope, $staff, at: '2027-06-01T10:00:00Z', documentId: $longHandle));
        $second = $this->runAsStaff($staff, fn (): array => $op->handle($scope, $staff, at: '2027-06-01T11:00:00Z', documentId: $longHandle));
        self::assertNotSame($first['requestKey'], $second['requestKey']);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function runAsStaff(StaffUser $staff, callable $callback): mixed
    {
        return $this->app->make(WorkAuthentication::class)->run($staff, function () use ($callback): mixed {
            $tenant = $this->app->make(TenantContextResolver::class)->current();
            $dataScope = $this->app->make(DataScopeFactory::class)->forCurrentPrincipal($tenant);

            return $this->app->make(WorkScopeRunner::class)->run($dataScope, static fn (): mixed => $callback());
        });
    }

    private function grantPublisherStaff(): StaffUser
    {
        $staff = $this->createStaff();
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($staff, $this->siteId);

        return $staff;
    }

    private function createSealedPage(ExecutionContext $scope, string $slug, string $title): string
    {
        $dm = new DocumentManager(DB::connection());
        $dm->create($scope, new NewDocument($slug, NodeKind::Page, 'ru', $slug, $title));
        $rows = new SeedDocuments(DB::connection());
        $rows->draft($scope, $slug, [
            'slug' => $slug,
            'seo' => ['title' => $title, 'index' => true],
            'slots' => ['main' => [['instance' => 'h-1', 'type' => 'core.text-media', 'schemaVersion' => 1, 'variant' => 'default', 'overrides' => ['heading' => $title, 'text' => 'Текст страницы.']]]],
        ]);
        $rows->seal($scope, $slug);

        return $slug;
    }
}
