<?php

declare(strict_types=1);

namespace Tests\Feature\Forms;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Access\Contracts\AccessChecker;
use Flex\Access\GuestPrincipal;
use Flex\Forms\Events\DeliverFormSubmissionConsumer;
use Flex\Forms\Exceptions\FormException;
use Flex\Forms\FormsRepository;
use Flex\Forms\Inbox;
use Flex\Forms\Operations\SubmitFormOperation;
use Flex\Forms\Retention\RetentionPruner;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Enums\PrincipalType;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Foundation\Scheduling\Data\WakeupDelivery;
use Flex\Foundation\Scheduling\Data\WakeupRequest;
use Flex\Notifications\Inbox\Contracts\NotificationCenter;
use Flex\Notifications\Inbox\Data\CancelResult;
use Flex\Notifications\Inbox\Data\InboxPage;
use Flex\Notifications\Inbox\Data\InboxQuery;
use Flex\Notifications\Inbox\Data\NotificationContext;
use Flex\Notifications\Inbox\Data\NotificationInput;
use Flex\Notifications\Inbox\Data\NotificationRef;
use Flex\Notifications\Inbox\Data\UnreadCount;
use Flex\Operations\Invocation\Data\OperationContext;
use Flex\Outbox\Classic\ClassicDispatchResult;
use Flex\Outbox\Classic\ClassicOutboxDispatcher;
use Flex\Outbox\Classic\ClassicOutboxDriver;
use Flex\Outbox\Classic\ClassicOutboxEvent;
use Flex\Outbox\Classic\ClassicOutboxSchema;
use Flex\Webhooks\Contracts\WebhookHttpTransport;
use Flex\Webhooks\Contracts\WebhookSigner;
use Flex\Webhooks\Data\ValidatedWebhookRequest;
use Flex\Webhooks\Data\WebhookHttpResult;
use Flex\Webhooks\Data\WebhookSignedHeaders;
use Flex\Webhooks\Enums\WebhookFailureReason;
use Flex\Webhooks\Internal\StandardWebhookVerifier;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;
use Tests\Support\TestEnvironment;

final class FormIdempotencyAndRetentionTest extends TestCase
{
    private const string INSTALL_ID = '01950000-0000-7000-8000-000000000001';

    private const string TENANT_ID = '01950000-0000-7000-8000-000000000010';

    private const string SITE_ID = '01950000-0000-7000-8000-000000000100';

    private string $schemaName = '';

    private ?Container $previousContainer = null;

    private ?ConnectionInterface $connection = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->schemaName = 'p08_frm_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'));
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();

        $app->instance('db', $capsule->getDatabaseManager());
        $app->instance('db.schema', $capsule->getConnection()->getSchemaBuilder());
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $this->connection = $capsule->getConnection();
        DB::statement("CREATE SCHEMA {$this->schemaName}");
        DB::statement("SET search_path TO {$this->schemaName}");

        /** @var object $migration */
        $migration = require dirname(__DIR__, 3).'/packages/forms/database/migrations/2026_12_30_000400_create_frm_tables.php';
        if (method_exists($migration, 'up')) {
            $migration->up();
        }
        (new ClassicOutboxSchema)->install($this->connection, $this->schemaName);
    }

    protected function tearDown(): void
    {
        if ($this->connection instanceof ConnectionInterface && $this->schemaName !== '') {
            DB::statement('SET search_path TO public');
            DB::statement("DROP SCHEMA IF EXISTS {$this->schemaName} CASCADE");
        }
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public function test_idempotency_notification_hmac_webhook_and_retention_pruning(): void
    {
        $conn = $this->connection ?? throw new \LogicException('DB not initialized.');
        $repo = new FormsRepository($conn);
        $ctx = new ExecutionContext(
            installationId: self::INSTALL_ID,
            tenantId: self::TENANT_ID,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension(self::TENANT_ID, 'site', self::SITE_ID),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );
        $opCtx = OperationContext::full(GuestPrincipal::instance(), $ctx->scope, 'ru', 'web');
        $senderHash = hash('sha256', 'visitor-1');
        $secretBytes = random_bytes(32);
        $webhookSecret = 'whsec_'.base64_encode($secretBytes);

        $notifications = new class implements NotificationCenter
        {
            /** @var list<NotificationInput> */
            public array $sent = [];

            public function notify(NotificationContext $context, NotificationInput $input): NotificationRef
            {
                $this->sent[] = $input;

                return new NotificationRef(
                    id: 'notif-'.count($this->sent),
                    recipient: $input->recipient,
                    eventType: $input->eventType,
                    revision: '1',
                    readAt: null,
                    cancelledAt: null,
                    related: $input->related,
                );
            }

            public function cancel(NotificationContext $context, string $notificationId): CancelResult
            {
                return new CancelResult(true, []);
            }

            public function markRead(NotificationContext $context, string $notificationId): void {}

            public function inbox(NotificationContext $context, InboxQuery $query): InboxPage
            {
                return new InboxPage([], null);
            }

            public function unreadCount(NotificationContext $context): UnreadCount
            {
                return UnreadCount::exact(0);
            }
        };

        $signer = new readonly class($secretBytes) implements WebhookSigner
        {
            public function __construct(private string $secretBytes) {}

            public function sign(string $deliveryId, int $timestamp, string $rawBody, array $secretRefs): WebhookSignedHeaders
            {
                $sig = 'v1,'.base64_encode(hash_hmac('sha256', "{$deliveryId}.{$timestamp}.{$rawBody}", $this->secretBytes, true));

                return new WebhookSignedHeaders($deliveryId, $timestamp, [$sig]);
            }
        };

        $transport = new class implements WebhookHttpTransport
        {
            public ?int $status = 200;

            /** @var list<ValidatedWebhookRequest> */
            public array $requests = [];

            public function send(ValidatedWebhookRequest $request): WebhookHttpResult
            {
                $this->requests[] = $request;

                return new WebhookHttpResult($this->status, null, $this->status === null ? WebhookFailureReason::AckUnknown : null, 1);
            }
        };

        $repo->createForm(
            scope: $ctx,
            handle: 'contact',
            title: 'Contact us',
            schemaJson: [
                'fields' => [
                    'email' => ['type' => 'email', 'required' => true, 'maxLength' => 254],
                    'message' => ['type' => 'string', 'required' => true, 'maxLength' => 4000],
                ],
            ],
            retentionDays: 30,
            notifyConfig: [
                'recipients' => [['kind' => 'user', 'id' => 'staff-1']],
                'webhook' => ['url' => 'https://hooks.example.test/forms', 'secretRefs' => ['primary'], 'address' => '93.184.215.14'],
            ],
            webhookEvent: 'forms.submission.received',
        );

        $outboxDriver = new ClassicOutboxDriver(schema: $this->schemaName);
        $op = new SubmitFormOperation(
            forms: $repo,
            rateLimitGuard: static fn (): bool => true,
            eventPublisher: $outboxDriver,
        );
        $consumer = new DeliverFormSubmissionConsumer(
            forms: $repo,
            notifications: $notifications,
            webhookSigner: $signer,
            webhookTransport: $transport,
        );
        $dispatcher = new ClassicOutboxDispatcher($outboxDriver);

        // 1. Missing Idempotency-Key rejected (400).
        try {
            $op->handle($ctx, $opCtx, 'contact', ['email' => 'a@example.test', 'message' => 'hi'], null, $senderHash);
            self::fail('Expected missing_idempotency_key.');
        } catch (FormException $e) {
            self::assertSame('missing_idempotency_key', $e->errorCode);
            self::assertSame(400, $e->httpStatus);
        }

        // 2. LocalFastRead mutation forbidden.
        try {
            $op->handle($ctx, OperationContext::localFastRead(GuestPrincipal::instance(), $ctx->scope, 'ru', 'web'), 'contact', ['email' => 'a@example.test', 'message' => 'hi'], 'key-fast', $senderHash);
            self::fail('Expected LocalFastRead rejection.');
        } catch (FormException $e) {
            self::assertSame('local_fast_read_mutation_forbidden', $e->errorCode);
        }

        // 3. Honeypot rejected (422).
        try {
            $op->handle($ctx, $opCtx, 'contact', ['_hp' => 'bot', 'email' => 'a@example.test', 'message' => 'hi'], 'key-hp', $senderHash);
            self::fail('Expected honeypot rejection.');
        } catch (FormException $e) {
            self::assertSame('honeypot_triggered', $e->errorCode);
        }

        // 3b. Rate limit rejected (429).
        $rateLimitedOp = new SubmitFormOperation(
            forms: $repo,
            rateLimitGuard: static fn (): bool => false,
        );
        try {
            $rateLimitedOp->handle($ctx, $opCtx, 'contact', ['email' => 'a@example.test', 'message' => 'hi'], 'key-rl', $senderHash);
            self::fail('Expected rate_limited rejection.');
        } catch (FormException $e) {
            self::assertSame('rate_limited', $e->errorCode);
            self::assertSame(429, $e->httpStatus);
        }

        $now = new DateTimeImmutable('2026-12-30T10:00:00+00:00');
        $payload = ['email' => 'visitor@example.test', 'message' => 'Hello FlexCMS'];

        // A withdrawal between reading the browser permit and persisting must leave no traces.
        try {
            $op->handle($ctx, $opCtx, 'contact', $payload, 'withdrawn', $senderHash, $now,
                beforePersist: static function () use ($conn): never {
                    self::assertGreaterThan(0, $conn->transactionLevel());
                    throw new FormException('form_changed', 409);
                });
            self::fail('Expected release revalidation to abort the write.');
        } catch (FormException $e) {
            self::assertSame('form_changed', $e->errorCode);
            self::assertSame(0, $conn->table('frm_submissions')->count());
            self::assertSame(0, $conn->table('sys_outbox_events')->count());
        }

        // 4. First valid submission writes 1 row + 1 outbox event in the same transaction; nothing sent synchronously.
        $first = $op->handle($ctx, $opCtx, 'contact', $payload, 'idem-001', $senderHash, $now);
        self::assertFalse($first->replayed);
        self::assertSame(201, $first->httpStatus);
        self::assertSame($first->submissionId, $first->outboxEventId);
        self::assertSame(1, $conn->table('sys_outbox_events')->count());
        self::assertCount(0, $notifications->sent);
        self::assertCount(0, $transport->requests);

        // A refused webhook is not a delivery. It does not hold the next submission or repeat the notification.
        $second = $op->handle($ctx, $opCtx, 'contact', ['message' => 'Second'] + $payload, 'idem-002', $senderHash, $now);
        $attempt = static fn (): ClassicDispatchResult => $dispatcher->dispatchBatch(
            db: $conn,
            consumer: DeliverFormSubmissionConsumer::CONSUMER_NAME,
            workerId: 'forms-test-worker',
            handler: static fn (ClassicOutboxEvent $event) => $consumer->consume($ctx, $event),
        );
        foreach ([503, null] as $status) {
            $transport->status = $status;
            self::assertSame([2, 0, 2], [($refused = $attempt())->claimedCount, $refused->sentCount, $refused->failedCount]);
            self::assertSame(0, $conn->table('sys_outbox_receipts')->count());
            $conn->table('sys_outbox_events')->update(['available_at' => $conn->raw("now() - interval '1 second'")]);
        }
        $conn->table('sys_outbox_events')->where('event_id', $second->outboxEventId)->delete();
        $conn->table('frm_submissions')->where('id', $second->submissionId)->delete();
        $notifications->sent = [];
        $transport->status = 200;

        // 4b. Outbox delivery dispatches 1 notification and 1 valid HMAC-signed webhook.
        $dispatched = $dispatcher->dispatchBatch(
            db: $conn,
            consumer: DeliverFormSubmissionConsumer::CONSUMER_NAME,
            workerId: 'forms-test-worker',
            handler: static fn (ClassicOutboxEvent $event) => $consumer->consume($ctx, $event),
        );
        self::assertSame(1, $dispatched->sentCount);
        self::assertCount(1, $notifications->sent);
        self::assertCount(5, $transport->requests);

        $req = array_last($transport->requests);
        self::assertInstanceOf(ValidatedWebhookRequest::class, $req);
        $verifier = new StandardWebhookVerifier(300);
        self::assertTrue($verifier->verify(
            deliveryId: $req->signatureHeaders['webhook-id'],
            timestamp: (int) $req->signatureHeaders['webhook-timestamp'],
            rawBody: $req->body,
            signatureHeader: $req->signatureHeaders['webhook-signature'],
            secret: $webhookSecret,
            now: $now->getTimestamp(),
        ));

        // 5. Exact replay returns same ID with Idempotent-Replayed: true and NO extra outbox row / notification / webhook.
        $replay = $op->handle($ctx, $opCtx, 'contact', $payload, 'idem-001', $senderHash, $now);
        self::assertTrue($replay->replayed);
        self::assertSame($first->submissionId, $replay->submissionId);
        self::assertSame(200, $replay->httpStatus);
        self::assertSame('true', $replay->headers['Idempotent-Replayed'] ?? null);
        self::assertNull($replay->outboxEventId);
        self::assertSame(1, $conn->table('frm_submissions')->count());
        self::assertSame(1, $conn->table('sys_outbox_events')->count());
        $dispatcher->dispatchBatch(
            db: $conn,
            consumer: DeliverFormSubmissionConsumer::CONSUMER_NAME,
            workerId: 'forms-test-worker',
            handler: static fn (ClassicOutboxEvent $event) => $consumer->consume($ctx, $event),
        );
        self::assertCount(1, $notifications->sent);
        self::assertCount(5, $transport->requests);

        // 5b. Absent NotificationCenter skips notification delivery gracefully.
        $nullNotifConsumer = new DeliverFormSubmissionConsumer(forms: $repo);
        $noNotifEvent = new ClassicOutboxEvent(
            eventId: '01950000-0000-7000-8000-000000009999',
            seq: 99,
            installationId: $ctx->tenantId,
            scopeType: 'site',
            scopeId: $ctx->scope->scopeId,
            orderingKey: 'frm.form:contact',
            eventType: SubmitFormOperation::EVENT_SUBMISSION_RECEIVED,
            payload: [
                'installationId' => $ctx->installationId,
                'siteId' => $ctx->scope->scopeId,
                'formHandle' => 'contact',
                'submissionId' => $first->submissionId,
                'submittedAt' => $now->format(DATE_ATOM),
            ],
            status: 'processing',
            attempts: 1,
            leaseOwner: 'forms-test-worker',
            leaseExpiresAtRaw: null,
            availableAtRaw: $now->format(DATE_ATOM),
            lastError: null,
            createdAtRaw: $now->format(DATE_ATOM),
        );
        $nullNotifConsumer->consume($ctx, $noNotifEvent);
        self::assertCount(1, $notifications->sent);

        // 6. Payload mismatch with same key -> 422 idempotency_payload_mismatch.
        try {
            $op->handle($ctx, $opCtx, 'contact', ['email' => 'visitor@example.test', 'message' => 'Changed'], 'idem-001', $senderHash, $now);
            self::fail('Expected idempotency_payload_mismatch.');
        } catch (FormException $e) {
            self::assertSame('idempotency_payload_mismatch', $e->errorCode);
            self::assertSame(422, $e->httpStatus);
        }

        // 7. Insert one expired submission (45 days old > 30 retention_days) and run RetentionPruner via WakeupDelivery.
        $expired = $op->handle($ctx, $opCtx, 'contact', ['email' => 'old@example.test', 'message' => 'Old'], 'idem-old', $senderHash, $now->modify('-45 days'));
        self::assertSame(2, $conn->table('frm_submissions')->count());

        $pruner = new RetentionPruner($repo);
        $delivery = new WakeupDelivery(
            request: new WakeupRequest(
                scope: new DataScope(
                    deploymentId: 'dep-1',
                    accountId: self::TENANT_ID,
                    workspaceId: null,
                    bindingId: 'bind-1',
                    bindingGeneration: 1,
                    accountIncarnation: 'inc-1',
                    restoreEpoch: str_repeat('a', 64),
                    principalKind: 'service',
                    principalId: 'forms.retention',
                ),
                kind: RetentionPruner::WAKEUP_KIND,
                handlerVersion: RetentionPruner::WAKEUP_VERSION,
                requestKey: 'site:'.self::SITE_ID,
                fireAt: $now,
                window: null,
                payload: new JsonDocument(json_encode([
                    'installation_id' => self::INSTALL_ID,
                    'site_id' => self::SITE_ID,
                    'as_of' => $now->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
                ], JSON_THROW_ON_ERROR)),
            ),
            context: new TenantContext(new AccountRef(self::TENANT_ID, self::TENANT_ID, 'active', [], []), boxed: true),
            generation: 1,
            attempt: 1,
            idempotencyKey: 'prune-1',
        );
        $pruner->handle($delivery);

        self::assertSame(1, $conn->table('frm_submissions')->count());
        self::assertSame([$first->submissionId], $conn->table('frm_submissions')->pluck('id')->all());
        self::assertNotSame($expired->submissionId, $conn->table('frm_submissions')->value('id'));

        // 8. Inbox enforces default-deny AccessChecker.
        $staff = new class implements Principal
        {
            public function principalId(): string
            {
                return 'staff-1';
            }

            public function principalType(): PrincipalType
            {
                return PrincipalType::User;
            }
        };
        $denyInbox = new Inbox($repo, new class implements AccessChecker
        {
            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return false;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return false;
            }
        });
        try {
            $denyInbox->index($ctx, $staff);
            self::fail('Expected forbidden on Inbox without submissions.read.');
        } catch (FormException $e) {
            self::assertSame(403, $e->httpStatus);
        }

        $allowInbox = new Inbox($repo, new class implements AccessChecker
        {
            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return $entityKey === 'frm.submission' && $action === 'submissions.read';
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return true;
            }
        });
        self::assertCount(1, $allowInbox->index($ctx, $staff));
    }

    public function test_schemaless_form_rejects_excessive_fields_oversized_values_and_non_finite_floats(): void
    {
        $conn = $this->connection ?? throw new \LogicException('DB not initialized.');
        $repo = new FormsRepository($conn);
        $ctx = new ExecutionContext(
            installationId: self::INSTALL_ID,
            tenantId: self::TENANT_ID,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension(self::TENANT_ID, 'site', self::SITE_ID),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );
        $repo->createForm($ctx, 'freeform', 'Freeform', []);

        $submit = new SubmitFormOperation(forms: $repo, rateLimitGuard: static fn (): bool => true);
        $opCtx = OperationContext::full(GuestPrincipal::instance(), $ctx->scope, 'ru', 'web');
        $senderHash = hash('sha256', 'visitor-bounds');

        $tooMany = [];
        for ($i = 1; $i <= SubmitFormOperation::MAX_SCHEMALESS_FIELDS + 1; $i++) {
            $tooMany["f{$i}"] = 'v';
        }
        try {
            $submit->handle($ctx, $opCtx, 'freeform', $tooMany, 'idem-too-many', $senderHash);
            self::fail('Expected 422 for >100 schemaless fields.');
        } catch (FormException $e) {
            self::assertSame(422, $e->httpStatus);
        }

        try {
            $submit->handle($ctx, $opCtx, 'freeform', ['note' => str_repeat('x', SubmitFormOperation::MAX_SCHEMALESS_VALUE_BYTES + 1)], 'idem-big-val', $senderHash);
            self::fail('Expected 422 for oversized schemaless string value.');
        } catch (FormException $e) {
            self::assertSame(422, $e->httpStatus);
        }

        try {
            $submit->handle($ctx, $opCtx, 'freeform', ['ratio' => INF], 'idem-inf', $senderHash);
            self::fail('Expected 422 for non-finite float.');
        } catch (FormException $e) {
            self::assertSame(422, $e->httpStatus);
        }
    }
}
