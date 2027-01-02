<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use App\Composition\Capability;
use App\Composition\Compositions;
use App\Composition\Edition;
use DateTimeImmutable;
use DateTimeZone;
use Flex\Access\GuestPrincipal;
use Flex\Forms\Data\FormEntry;
use Flex\Forms\Data\NewForm;
use Flex\Forms\FormsRepository;
use Flex\Forms\Operations\SubmitFormOperation;
use Flex\Forms\Webhooks\FormSubmissionWebhookProjector;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Foundation\Context\Contracts\StoredWorkIssuer;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\Laravel\DatabaseScopeControl;
use Flex\Foundation\Data\Contracts\DataScopeCodec;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Foundation\Messaging\Contracts\MessageContractRegistry;
use Flex\Foundation\Messaging\Data\MessageContract;
use Flex\Foundation\Messaging\Data\MessageEnvelope;
use Flex\Foundation\Messaging\Data\MessagePayload;
use Flex\Foundation\Messaging\Enums\MessageClass;
use Flex\Foundation\Messaging\Enums\PiiClass;
use Flex\Foundation\Messaging\Exceptions\InvalidMessage;
use Flex\Foundation\Messaging\Support\MessageEnvelopeMapper;
use Flex\Identity\Models\StaffUser;
use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Json\JcsDigest;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Invocation\Data\OperationContext;
use Flex\Operations\Validation\Laravel\JsonCanonical;
use Flex\Outbox\Classic\ClassicOutboxEvent;
use Flex\Outbox\Contracts\EventPublisherInterface;
use Flex\Setup\SetupPhysicalBindingVerifier;
use Flex\Webhooks\Contracts\WebhookEgressPolicy;
use Flex\Webhooks\Contracts\WebhookSubscriptionStore;
use Flex\Webhooks\Data\WebhookDestination;
use Flex\Webhooks\Data\WebhookSubscription;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AssembledAppTestCase;
use Tests\Support\TestEnvironment;

final class AssembledWebhookOutboxTest extends AssembledAppTestCase
{
    private const string EPOCH = '0000000000000000000000000000000000000000000000000000000000000000';

    private string $directory = '';

    private string $controlSchema = '';

    private string $deploymentId = '';

    protected function additionalProviders(): array
    {
        return array_values(array_diff(
            Compositions::providersFor(Edition::Cms, Capability::Webhooks),
            Compositions::providersFor(Edition::Cms),
        ));
    }

    protected function configureAssembledApplication(Repository $config): void
    {
        $schema = ['form_handle' => 'string', 'submission_id' => 'string'];
        $config->set('flex-webhooks.topics', [[
            'name' => 'forms.submission.received',
            'version' => 1,
            'major' => 'v1',
            'schema' => $schema,
            'schema_hash' => hash('sha256', JsonCanonical::encode($schema)),
            'pii_class' => 'none',
            'projector_service' => 'forms.submission.projector',
        ]]);
        $config->set('flex-webhooks.projectors', [
            'forms.submission.projector' => FormSubmissionWebhookProjector::class,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(__DIR__, 3);
        $this->controlSchema = 'assembled_wh_ctrl_'.bin2hex(random_bytes(4));
        $this->deploymentId = (string) Str::uuid7();
        $this->directory = sys_get_temp_dir().'/flex-wh-assembled-'.bin2hex(random_bytes(6));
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

        $this->app->instance(WebhookEgressPolicy::class, new class implements WebhookEgressPolicy
        {
            public function allows(DataScope $scope, WebhookDestination $destination): bool
            {
                return $destination->host !== 'blocked.example.test';
            }
        });

        $this->app->extend(MessageContractRegistry::class, static function (MessageContractRegistry $inner): MessageContractRegistry {
            $contract = new MessageContract(
                name: 'forms.submission.received',
                version: 1,
                class: MessageClass::IntegrationEvent,
                owner: 'flexcms/forms',
                maxPiiClass: PiiClass::None,
                channel: 'forms',
            );

            return new readonly class($inner, $contract) implements MessageContractRegistry
            {
                public function __construct(
                    private MessageContractRegistry $inner,
                    private MessageContract $contract,
                ) {}

                public function has(string $name, int $version): bool
                {
                    return ($name === $this->contract->name && $version === $this->contract->version)
                        || $this->inner->has($name, $version);
                }

                public function get(string $name, int $version): MessageContract
                {
                    if ($name === $this->contract->name && $version === $this->contract->version) {
                        return $this->contract;
                    }

                    return $this->inner->get($name, $version);
                }

                public function all(): array
                {
                    return [...$this->inner->all(), $this->contract];
                }
            };
        });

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
            $root.'/core/webhooks/database/migrations/tenant',
            $root.'/packages/forms/database/migrations',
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

        $this->enterSite($this->siteId);
    }

    protected function tearDown(): void
    {
        if ($this->controlSchema !== '') {
            DB::connection('control')->statement('DROP SCHEMA IF EXISTS '.$this->controlSchema.' CASCADE');
        }
        if ($this->directory !== '') {
            (new Filesystem)->deleteDirectory($this->directory);
        }
        parent::tearDown();
    }

    public function test_form_submission_fans_out_to_active_subscriptions_once_and_respects_isolation_and_egress(): void
    {
        $siteA = $this->siteId;
        $siteB = $this->createSite('other');
        DB::table('site_sites')->where('site_id', $siteB)->update(['account_id' => $this->installationId]);

        $staff = $this->createStaff();
        $this->actingAs($staff, StaffUser::AUTH_GUARD);

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $store = $this->app->make(WebhookSubscriptionStore::class);
        $scopeA = $this->app->make(DataScopeFactory::class)->forCurrentPrincipal($this->app->make(TenantContextResolver::class)->current());

        $store->create($scopeA, new WebhookSubscription('sub-a1', 0, 'v1', 'forms.submission.received', 1, 'https://hooks-a1.example.test/receive', 'active', 'none', ['wh_key_a1'], $now, $now), false, true);
        $store->create($scopeA, new WebhookSubscription('sub-a2', 0, 'v1', 'forms.submission.received', 1, 'https://hooks-a2.example.test/receive', 'active', 'none', ['wh_key_a2'], $now, $now), false, true);
        $revoked = $store->create($scopeA, new WebhookSubscription('sub-revoked', 0, 'v1', 'forms.submission.received', 1, 'https://revoked.example.test/receive', 'active', 'none', ['wh_key_rev'], $now, $now), false, true);
        $store->disable($scopeA, $revoked->id, $revoked->revision);

        // Forbidden URL rejected by WebhookEgressPolicy.
        try {
            $store->create($scopeA, new WebhookSubscription('sub-blocked', 0, 'v1', 'forms.submission.received', 1, 'https://blocked.example.test/receive', 'active', 'none', ['wh_key_blk'], $now, $now), false, true);
            self::fail('Expected egress policy denial.');
        } catch (ApiError $e) {
            self::assertSame(422, $e->status);
        }

        // Subscription in site B must not receive site A events.
        $this->enterSite($siteB);
        $scopeB = $this->app->make(DataScopeFactory::class)->forCurrentPrincipal($this->app->make(TenantContextResolver::class)->current());
        $store->create($scopeB, new WebhookSubscription('sub-b1', 0, 'v1', 'forms.submission.received', 1, 'https://hooks-b1.example.test/receive', 'active', 'none', ['wh_key_b1'], $now, $now), false, true);

        // Submit form on site A.
        $this->enterSite($siteA);
        $execA = $this->app->make(ExecutionContext::class);
        $this->app->make(FormsRepository::class)->createForm(
            $execA,
            new NewForm(
                handle: 'contact',
                title: 'Contact',
                schemaJson: ['fields' => ['email' => ['type' => 'email', 'required' => true, 'maxLength' => 254]]],
                notifyConfig: [],
            ),
        );
        $res = $this->app->make(SubmitFormOperation::class)->handle(
            $execA,
            OperationContext::full(GuestPrincipal::instance(), $execA->scope, 'ru', 'web'),
            new FormEntry(
                'contact',
                ['email' => 'guest@example.test'],
                'ca09-form-1',
                hash('sha256', 'visitor'),
            ),
        );

        // Undeclared topic must be skipped before Inbox::claim.
        $undeclaredId = $this->publishTestEvent($execA, 'test.unsubscribed', 1);

        // Stale pre-restore event must produce 0 deliveries and 0 api.webhooks receipts.
        $staleId = $this->publishTestEvent($execA, 'forms.submission.received', 1, str_repeat('b', 64), [
            'submissionId' => (string) Str::uuid7(),
            'formId' => (string) Str::uuid7(),
            'formHandle' => 'contact',
            'submittedAt' => $now->format('Y-m-d\TH:i:s.u\Z'),
        ]);

        // H1: Run CLI worker with NO authenticated staff user!
        $this->app['auth']->forgetGuards();
        $exit = Artisan::call('flex:events:work', ['--once' => true, '--json' => true]);
        $out = trim(Artisan::output());
        self::assertSame(Command::SUCCESS, $exit, $out);
        /** @var array{ok: bool, failed: int} $summary */
        $summary = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($summary['ok'], $out);
        $errors = DB::table('sys_outbox_events')->whereNotNull('last_error')->get(['event_type', 'last_error'])->all();
        self::assertSame(0, $summary['failed'], $out.' errors='.json_encode($errors));

        $deliveries = DB::table('sys_api_webhook_deliveries')->orderBy('subscription_id')->get();
        self::assertCount(2, $deliveries);
        self::assertSame(['sub-a1', 'sub-a2'], $deliveries->pluck('subscription_id')->all());
        self::assertSame(['pending', 'pending'], $deliveries->pluck('status')->all());
        $firstBody = $deliveries[0]->body ?? '';
        self::assertIsString($firstBody);
        self::assertStringContainsString($res->submissionId, $firstBody);
        $firstScope = $deliveries[0]->scope ?? '';
        self::assertIsString($firstScope);
        $decodedScope = json_decode($firstScope, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decodedScope);
        self::assertSame('agent', $decodedScope['principal_kind'] ?? $decodedScope['principalKind'] ?? null);
        self::assertSame('flexcms/webhooks:fanout', $decodedScope['principal_id'] ?? $decodedScope['principalId'] ?? null);

        // Stale event produced 0 api.webhooks receipts and 0 deliveries.
        self::assertSame(0, DB::table('sys_outbox_receipts')->where('event_id', $staleId)->where('consumer', 'api.webhooks')->count());

        // Undeclared event succeeded without claiming api.webhooks inbox receipt.
        self::assertSame('sent', DB::table('sys_outbox_events')->where('event_id', $undeclaredId)->value('status'));
        self::assertSame(0, DB::table('sys_outbox_receipts')->where('event_id', $undeclaredId)->where('consumer', 'api.webhooks')->count());

        // L8: Real Inbox::claim() deduplication — remove ONLY the outer consumer receipt and reset event to pending.
        DB::table('sys_outbox_receipts')
            ->where('event_id', $res->outboxEventId)
            ->where('consumer', 'flexcms/webhooks:fanout')
            ->delete();
        DB::table('sys_outbox_events')
            ->where('event_id', $res->outboxEventId)
            ->update(['status' => 'pending', 'available_at' => DB::raw('pg_catalog.clock_timestamp()')]);

        $retryExit = Artisan::call('flex:events:work', ['--once' => true, '--json' => true]);
        $retryOut = trim(Artisan::output());
        self::assertSame(Command::SUCCESS, $retryExit, $retryOut);
        /** @var array{failed: int} $retrySummary */
        $retrySummary = json_decode($retryOut, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0, $retrySummary['failed']);
        self::assertSame(2, DB::table('sys_api_webhook_deliveries')->count());

        // H2 + M6: sealed workspace event (workspaceId !== bindingId) resumed via StoredWorkRunner::runStored().
        $this->actingAs($staff, StaffUser::AUTH_GUARD);
        $this->enterSite($siteA);
        $signedScope = $this->app->make(DataScopeFactory::class)->forCurrentPrincipal($this->app->make(TenantContextResolver::class)->current());
        self::assertNotSame($signedScope->workspaceId, $signedScope->bindingId);
        $signedId = (string) Str::uuid7();
        $signedFormId = (string) Str::uuid7();
        DB::transaction(function () use ($signedScope, $signedId, $signedFormId, $now): void {
            $this->appendSealedMessage(
                connection: DB::connection(),
                message: new MessageEnvelope(
                    messageId: $signedId,
                    source: 'urn:flexcms:forms',
                    name: 'forms.submission.received',
                    contractVersion: 1,
                    occurredAt: $now,
                    scope: $signedScope,
                    payload: new MessagePayload([
                        'formHandle' => 'contact',
                        'formId' => $signedFormId,
                        'submissionId' => $signedId,
                        'submittedAt' => $now->format('Y-m-d\TH:i:s.u\Z'),
                    ]),
                    piiClass: PiiClass::None,
                    subject: new EntityHandle('forms.submission'),
                    correlationId: $signedId,
                ),
            );
        });
        $this->app['auth']->forgetGuards();
        $signedExit = Artisan::call('flex:events:work', ['--once' => true, '--json' => true]);
        $signedOut = trim(Artisan::output());
        self::assertSame(Command::SUCCESS, $signedExit, $signedOut);
        /** @var array{failed: int} $signedSummary */
        $signedSummary = json_decode($signedOut, true, flags: JSON_THROW_ON_ERROR);
        $signedErrors = DB::table('sys_outbox_events')->whereNotNull('last_error')->get(['event_type', 'last_error'])->all();
        self::assertSame(0, $signedSummary['failed'], $signedOut.' errors='.json_encode($signedErrors));
        self::assertSame(4, DB::table('sys_api_webhook_deliveries')->count());

        // Tampered seal must fail closed without creating deliveries.
        $this->actingAs($staff, StaffUser::AUTH_GUARD);
        $tamperedId = (string) Str::uuid7();
        DB::transaction(function () use ($signedScope, $tamperedId, $signedFormId, $now): void {
            $this->appendSealedMessage(
                connection: DB::connection(),
                message: new MessageEnvelope(
                    messageId: $tamperedId,
                    source: 'urn:flexcms:forms',
                    name: 'forms.submission.received',
                    contractVersion: 1,
                    occurredAt: $now,
                    scope: $signedScope,
                    payload: new MessagePayload([
                        'formHandle' => 'contact',
                        'formId' => $signedFormId,
                        'submissionId' => $tamperedId,
                        'submittedAt' => $now->format('Y-m-d\TH:i:s.u\Z'),
                    ]),
                    piiClass: PiiClass::None,
                    subject: new EntityHandle('forms.submission'),
                    correlationId: $tamperedId,
                ),
            );
        });
        $tamperedRow = DB::table('sys_outbox_events')->where('event_id', $tamperedId)->first();
        self::assertNotNull($tamperedRow);
        $rawTampered = $tamperedRow->payload ?? '';
        self::assertIsString($rawTampered);
        $tamperedPayload = json_decode($rawTampered, true, flags: JSON_THROW_ON_ERROR);
        $tamperedPayload['_messaging']['seal'] = str_repeat('0', 64);
        DB::table('sys_outbox_events')->where('event_id', $tamperedId)->update(['payload' => json_encode($tamperedPayload, JSON_THROW_ON_ERROR)]);
        self::assertSame(Command::SUCCESS, Artisan::call('flex:events:work', ['--once' => true, '--json' => true]));
        self::assertSame(4, DB::table('sys_api_webhook_deliveries')->count());
        self::assertSame(1, (int) DB::table('sys_outbox_events')->where('event_id', $tamperedId)->value('attempts'));
    }

    public function test_mapper_rejects_malformed_messaging_fields_and_conflicting_versions(): void
    {
        $exec = $this->app->make(ExecutionContext::class);
        $codec = $this->app->make(DataScopeCodec::class);
        foreach ([
            ['_messaging' => ['pii_class' => 'sensitive']],
            ['_eventVersion' => 1, '_messaging' => ['contract_version' => 2]],
            ['_messaging' => ['occurred_at' => 'yesterday']],
            ['_messaging' => ['subject' => 'invalid']],
            ['_messaging' => ['scope' => 'invalid']],
        ] as $badPayload) {
            $event = new ClassicOutboxEvent(
                eventId: '01950000-0000-7000-8000-000000000099',
                seq: 1,
                installationId: $exec->tenantId,
                scopeType: 'site',
                scopeId: $exec->scope->scopeId,
                orderingKey: 'test:1',
                eventType: 'forms.submission.received',
                payload: $badPayload,
                status: 'pending',
                attempts: 0,
                leaseOwner: null,
                leaseExpiresAtRaw: null,
                availableAtRaw: '2026-12-31T00:00:00Z',
                lastError: null,
                createdAtRaw: '2026-12-31T00:00:00Z',
            );
            try {
                MessageEnvelopeMapper::fromOutboxEvent($exec, $event, $codec, 'flexcms/webhooks:fanout');
                self::fail('Expected InvalidMessage for payload: '.json_encode($badPayload));
            } catch (InvalidMessage) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @param array<string, mixed> $extra */
    private function publishTestEvent(ExecutionContext $scope, string $eventType, int $version, ?string $restoreEpoch = null, array $extra = []): string
    {
        $eventId = (string) Str::uuid7();
        $epoch = $restoreEpoch ?? $scope->restoreEpoch;
        $payload = [
            '_context' => ['restoreEpoch' => $epoch] + $scope->toScalarProjection(),
            '_eventVersion' => $version,
            'installationId' => $scope->installationId,
            'siteId' => $scope->scope->scopeId,
            'restoreEpoch' => $epoch,
        ] + $extra;
        $canonical = (new JcsCanonicalizer)->canonicalize(json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        ));
        DB::transaction(function () use ($scope, $eventId, $eventType, $version, $payload, $canonical): void {
            $this->app->make(EventPublisherInterface::class)->publish(DB::connection(), new EventEnvelope(
                eventId: $eventId,
                eventType: $eventType,
                schemaVersion: $version,
                occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                producerCell: 'test',
                routingScope: 'intra_account',
                accountId: $scope->tenantId,
                scopeId: $scope->scope->scopeId,
                originScopeType: 'site',
                originScopeId: $scope->scope->scopeId,
                actorType: 'system',
                actorId: null,
                activeRoleId: null,
                orderingKey: 'test:'.$eventId,
                orderingSeq: 1,
                revision: 0,
                payloadSha256: JcsDigest::ofCanonical($canonical)->value,
                traceparent: null,
                causationId: null,
                correlationId: $eventId,
                payload: $payload,
            ));
        });

        return $eventId;
    }

    private function appendSealedMessage(ConnectionInterface $connection, MessageEnvelope $message): void
    {
        $proof = $this->app->make(StoredWorkIssuer::class)->issue(
            scope: $message->scope,
            owner: MessageEnvelope::PROOF_OWNER,
            reference: $message->digest(),
        );
        $envelope = MessageEnvelopeMapper::toEventEnvelope(
            message: $message,
            encodedScope: $this->app->make(DataScopeCodec::class)->encode($message->scope),
            seal: $proof->seal,
        );
        $this->app->make(EventPublisherInterface::class)->publish($connection, $envelope);
    }
}
