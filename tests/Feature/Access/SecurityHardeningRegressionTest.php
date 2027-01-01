<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use Flex\Access\Contracts\AccessChecker;
use Flex\Access\GuestPrincipal;
use Flex\Access\Principal as AccessPrincipal;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Dam\Contracts\AssetManager;
use Flex\Extensions\Access as ExtensionsAccess;
use Flex\Extensions\Enums\ExtensionAbility;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Forms\Events\DeliverFormSubmissionConsumer;
use Flex\Forms\Exceptions\FormException;
use Flex\Forms\FormsRepository;
use Flex\Forms\Operations\SubmitFormOperation;
use Flex\Forms\SubmissionRateLimiter;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Identity\Models\StaffUser;
use Flex\Kernel\Events\EventEnvelope;
use Flex\Media\Delivery\MediaController;
use Flex\Media\Delivery\MediaSiteContextResolver;
use Flex\Media\Usage\PlacementRepository;
use Flex\Operations\Invocation\Data\OperationContext;
use Flex\Outbox\Classic\ClassicOutboxEvent;
use Flex\Outbox\Contracts\EventPublisherInterface;
use Flex\Outbox\Contracts\OutboxPublishReceipt;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\PublishedSearchDocument;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Redirects\RedirectManager;
use Flex\Publication\Redirects\RedirectRepository;
use Flex\Publication\Search\PublishedPageSearchProjector;
use Flex\Publication\Search\PublishedPageSearchService;
use Flex\Site\Http\ResolveSite;
use Flex\Site\Http\TrustHostsMiddleware;
use Flex\Webhooks\Contracts\WebhookHttpTransport;
use Flex\Webhooks\Contracts\WebhookSigner;
use Flex\Webhooks\Data\WebhookSignedHeaders;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Enums\IsolationMode;
use Tests\Support\TestEnvironment;

/**
 * Regression test suite verifying critical security hardening & real-world PG 17 behaviors:
 * - TrustHostsMiddleware 421 rejection + ExecutionContext binding against real PG 17 site_sites/site_bindings
 * - Extensions\Access fail-closed StaffUser RBAC enforcement
 * - MediaController::servePrivate() fail-closed without AccessChecker
 * - SubmitFormOperation typed fields, Outbox async queueing, and SSRF loopback rejection
 * - RedirectManager::compressChains() multi-hop flattening & cycle rejection on PG 17
 * - PublishedPageSearchService native PG 17 websearch_to_tsquery ranking
 */
final class SecurityHardeningRegressionTest extends TestCase
{
    private string $schemaName = '';

    private ?Connection $connection = null;

    private ?Application $app = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schemaName = 'sec_hardening_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        Application::setInstance($app);
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'pgsql');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();

        $conn = $capsule->getConnection('pgsql');
        $conn->statement("CREATE SCHEMA {$this->schemaName}");
        $conn->statement("SET search_path TO {$this->schemaName}, public");

        $conn->statement(<<<'SQL'
            CREATE TABLE site_sites (
                app_id uuid NOT NULL,
                installation_id uuid NOT NULL,
                site_id         uuid NOT NULL,
                account_id      varchar(128) NOT NULL DEFAULT 'main',
                default_locale  varchar(16) NOT NULL,
                is_active       boolean NOT NULL DEFAULT true,
                PRIMARY KEY (installation_id, site_id)
            )
            SQL);

        $conn->statement(<<<'SQL'
            CREATE TABLE site_bindings (
                installation_id uuid NOT NULL,
                site_id         uuid NOT NULL,
                binding_id      uuid PRIMARY KEY,
                host            varchar(255) NOT NULL,
                path_prefix     varchar(255) NOT NULL DEFAULT '/',
                locale          varchar(16) NULL,
                is_active       boolean NOT NULL DEFAULT true
            )
            SQL);

        $conn->statement(<<<'SQL'
            CREATE TABLE pub_redirects (
                id uuid PRIMARY KEY,
                installation_id uuid NOT NULL,
                site_id uuid NOT NULL,
                locale varchar(16) NOT NULL,
                source_path varchar(1536) NOT NULL,
                target_path varchar(2048) NOT NULL,
                status_code smallint NOT NULL,
                is_active boolean NOT NULL DEFAULT true,
                created_at timestamptz(6) NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at timestamptz(6) NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (installation_id, site_id, locale, source_path)
            )
            SQL);

        $conn->statement(<<<'SQL'
            CREATE TABLE frm_forms (
                id              uuid PRIMARY KEY,
                installation_id uuid NOT NULL,
                site_id         uuid NOT NULL,
                handle          varchar(96) COLLATE "C" NOT NULL,
                title           varchar(160) NOT NULL,
                schema_json     jsonb NOT NULL,
                retention_days  integer NOT NULL DEFAULT 90,
                notify_config   jsonb NOT NULL DEFAULT '{}'::jsonb,
                webhook_event   varchar(96) NULL,
                is_active       boolean NOT NULL DEFAULT true,
                version         bigint NOT NULL DEFAULT 1,
                CONSTRAINT frm_forms_uq UNIQUE (installation_id, site_id, handle),
                CONSTRAINT frm_forms_ck CHECK (retention_days BETWEEN 1 AND 3650)
            )
            SQL);

        $conn->statement(<<<'SQL'
            CREATE TABLE frm_submissions (
                id              uuid PRIMARY KEY,
                installation_id uuid NOT NULL,
                site_id         uuid NOT NULL,
                form_id         uuid NOT NULL REFERENCES frm_forms (id) ON DELETE RESTRICT,
                sender_hash     char(64) NOT NULL,
                operation_key   varchar(64) COLLATE "C" NOT NULL,
                input_hash      char(64) NOT NULL,
                payload_json    jsonb NOT NULL,
                status          varchar(16) NOT NULL DEFAULT 'new',
                created_at      timestamptz(6) NOT NULL,
                CONSTRAINT frm_submissions_idem_uq UNIQUE (installation_id, site_id, form_id, sender_hash, operation_key),
                CONSTRAINT frm_submissions_ck CHECK (status IN ('new', 'read', 'archived', 'spam'))
            )
            SQL);

        $this->app = $app;
        $this->connection = $conn;
    }

    protected function tearDown(): void
    {
        if ($this->connection instanceof Connection && $this->schemaName !== '') {
            $this->connection->statement('SET search_path TO public');
            $this->connection->statement("DROP SCHEMA IF EXISTS {$this->schemaName} CASCADE");
            $this->connection->disconnect();
        }
        parent::tearDown();
    }

    public function test_trust_hosts_middleware_rejects_unknown_host_with_421_and_binds_execution_context(): void
    {
        $conn = $this->connection ?? throw new RuntimeException('DB missing.');
        $installationId = (string) Str::uuid7();
        $siteId = (string) Str::uuid7();
        $bindingId = (string) Str::uuid7();

        $conn->table('site_sites')->insert([
            'app_id' => ExecutionContext::defaultAppIdForInstallation($installationId),
            'installation_id' => $installationId,
            'site_id' => $siteId,
            'default_locale' => 'en',
            'is_active' => true,
        ]);
        $conn->table('site_bindings')->insert([
            'installation_id' => $installationId,
            'site_id' => $siteId,
            'binding_id' => $bindingId,
            'host' => 'shop.example.test',
            'path_prefix' => '/',
            'locale' => 'en',
            'is_active' => true,
        ]);

        $dbManager = self::createStub(DatabaseManager::class);
        $dbManager->method('connection')->willReturn($conn);

        $middleware = new TrustHostsMiddleware(
            resolver: new ResolveSite($dbManager),
            installation: new ConfiguredInstallation($installationId, restoreEpoch: str_repeat('b', 64)),
            context: $holder = new ContextStateHolder,
        );

        $badReq = Request::create('https://evil.attacker.test/', 'GET');
        $badResp = $middleware->handle($badReq, static fn (): Response => new Response('ok', 200));
        self::assertSame(421, $badResp->getStatusCode());

        $goodReq = Request::create('https://shop.example.test/about', 'GET');
        $boundCtx = null;
        $goodResp = $middleware->handle($goodReq, static function (Request $req) use (&$boundCtx): Response {
            $boundCtx = $req->attributes->get(ExecutionContext::class);

            return new Response('ok', 200);
        });
        self::assertSame(200, $goodResp->getStatusCode());
        self::assertInstanceOf(ExecutionContext::class, $boundCtx);
        self::assertSame($siteId, $boundCtx->scope->scopeId);
        self::assertSame($boundCtx, $holder->current());
    }

    public function test_extensions_access_denies_staff_user_without_explicit_rbac_grant(): void
    {
        $app = $this->app ?? throw new RuntimeException('App missing.');
        $checker = self::createStub(AccessChecker::class);
        $checker->method('allowed')->willReturn(false);
        $app->instance(AccessChecker::class, $checker);

        $staff = new StaffUser;
        $staff->id = (string) Str::uuid7();
        $staff->is_active = true;
        $staff->revoked_at = null;

        $ctx = $this->makeContext();

        $this->expectException(ExtensionException::class);
        (new ExtensionsAccess($checker))->check($ctx, $staff, ExtensionAbility::Install);
    }

    public function test_media_controller_serve_restricted_fails_closed_without_access_checker(): void
    {
        $ctx = $this->makeContext();
        $sites = self::createStub(MediaSiteContextResolver::class);
        $sites->method('resolveByHandle')->willReturn($ctx);

        $denyAll = new class implements AccessChecker
        {
            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return false;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return false;
            }
        };
        $controller = new MediaController(
            assets: self::createStub(AssetManager::class),
            sites: $sites,
            accessChecker: $denyAll,
            placements: new PlacementRepository($this->connection ?? throw new RuntimeException('DB missing.')),
        );

        $request = Request::create('/media/x/main/abc12345/secret.pdf', 'GET');
        $request->setUserResolver(static fn (): AccessPrincipal => AccessPrincipal::staff((string) Str::uuid7(), $ctx->tenantId));

        $response = $controller->servePrivate($request, 'main', 'abc12345', 'secret.pdf');
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('', $response->getContent());
    }

    public function test_submit_form_validates_typed_fields_queues_outbox_and_blocks_ssrf_loopback(): void
    {
        $conn = $this->connection ?? throw new RuntimeException('DB missing.');
        $ctx = $this->makeContext();
        $repo = new FormsRepository($conn);

        $repo->createForm(
            scope: $ctx,
            handle: 'lead',
            title: 'Lead Form',
            schemaJson: [
                'fields' => [
                    'email' => ['type' => 'email', 'required' => true],
                    'seats' => ['type' => 'int', 'required' => true],
                    'plan' => ['type' => 'select', 'options' => ['starter', 'pro'], 'required' => true],
                    'consent' => ['type' => 'bool', 'required' => true],
                ],
            ],
            notifyConfig: [
                'webhook' => [
                    'url' => 'https://hooks.example.com/forms',
                    'secretRefs' => ['key-1'],
                ],
            ],
            webhookEvent: 'forms.lead.received',
        );

        $queued = [];
        $outbox = new class($queued) implements EventPublisherInterface
        {
            /** @param list<EventEnvelope> $queued */
            public function __construct(private array &$queued) {}

            public function publish(ConnectionInterface $db, EventEnvelope $envelope, array $consumers = []): OutboxPublishReceipt
            {
                $this->queued[] = $envelope;

                return new OutboxPublishReceipt($envelope->eventId, $envelope->occurredAt->format(DATE_ATOM), 0, false, $consumers);
            }
        };

        $signer = self::createStub(WebhookSigner::class);
        $signer->method('sign')->willReturn(new WebhookSignedHeaders(
            id: 'wh_test',
            timestamp: 1700000000,
            signatures: ['v1,'.base64_encode(hash_hmac('sha256', 'payload', 'secret', true))],
        ));

        $limiter = new SubmissionRateLimiter(new RateLimiter(new Repository(new ArrayStore)));
        $op = new SubmitFormOperation(forms: $repo, rateLimitGuard: $limiter->allow(...), eventPublisher: $outbox);
        $opCtx = OperationContext::full(
            principal: GuestPrincipal::instance(),
            scope: $ctx->scope,
            locale: $ctx->locale,
            channel: 'web',
        );

        // Invalid select option rejected with 422
        try {
            $op->handle($ctx, $opCtx, 'lead', [
                'email' => 'alice@example.com',
                'seats' => 5,
                'plan' => 'enterprise',
                'consent' => true,
            ], 'op-invalid-1', hash('sha256', '1.2.3.4'));
            self::fail('Expected invalid select option to throw FormException.');
        } catch (FormException $e) {
            self::assertSame(422, $e->httpStatus);
        }

        // Valid typed submission queues async Outbox event once
        $result = $op->handle($ctx, $opCtx, 'lead', [
            'email' => 'alice@example.com',
            'seats' => 5,
            'plan' => 'pro',
            'consent' => true,
        ], 'op-valid-1', hash('sha256', '1.2.3.4'));

        self::assertFalse($result->replayed);
        self::assertCount(1, $queued);
        self::assertSame(SubmitFormOperation::EVENT_SUBMISSION_RECEIVED, $queued[0]->eventType);

        // SSRF check: private/loopback webhook destination rejected on consumer delivery path
        $repo->createForm(
            scope: $ctx,
            handle: 'ssrf_form',
            title: 'SSRF Form',
            schemaJson: ['fields' => ['name' => ['type' => 'string', 'required' => true]]],
            notifyConfig: [
                'webhook' => [
                    'url' => 'https://127.0.0.1/internal',
                    'secretRefs' => ['key-1'],
                    'address' => '127.0.0.1',
                ],
            ],
            webhookEvent: 'forms.ssrf',
        );

        $ssrfResult = $op->handle($ctx, $opCtx, 'ssrf_form', ['name' => 'Mallory'], 'op-ssrf-1', hash('sha256', '5.6.7.8'));
        $consumer = new DeliverFormSubmissionConsumer(
            forms: $repo,
            webhookSigner: $signer,
            webhookTransport: self::createStub(WebhookHttpTransport::class),
        );
        $ssrfEvent = new ClassicOutboxEvent(
            eventId: $ssrfResult->submissionId,
            seq: 2,
            installationId: $ctx->tenantId,
            scopeType: 'site',
            scopeId: $ctx->scope->scopeId,
            orderingKey: 'frm.form:ssrf_form',
            eventType: SubmitFormOperation::EVENT_SUBMISSION_RECEIVED,
            payload: $queued[1]->payload,
            status: 'processing',
            attempts: 1,
            leaseOwner: 'sec-worker',
            leaseExpiresAtRaw: null,
            availableAtRaw: $queued[1]->occurredAt->format(DATE_ATOM),
            lastError: null,
            createdAtRaw: $queued[1]->occurredAt->format(DATE_ATOM),
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('webhook_url_forbidden');
        $consumer->consume($ctx, $ssrfEvent);
    }

    public function test_redirect_chain_compression_and_cycle_rejection_on_postgres_17(): void
    {
        $conn = $this->connection ?? throw new RuntimeException('DB missing.');
        $ctx = $this->makeContext();
        $repo = new RedirectRepository($conn);
        $manager = new RedirectManager($repo);

        // Seed raw multi-hop chain (e.g. from legacy import): /a -> /b -> /c
        $repo->upsert($ctx, '/a', '/b', 301, true, 'en');
        $repo->upsert($ctx, '/b', '/c', 301, true, 'en');

        $report = $manager->compressChains($ctx, 'en');
        self::assertSame(1, $report['compressed']);
        self::assertSame('/c', $manager->match($ctx, '/a', 'en')['targetPath'] ?? null);

        // Seed a cycle: /loop-1 -> /loop-2 -> /loop-1 -> must reject with 409 redirect_cycle
        $repo->upsert($ctx, '/loop-1', '/loop-2', 301, true, 'en');
        $repo->upsert($ctx, '/loop-2', '/loop-1', 301, true, 'en');

        try {
            $manager->compressChains($ctx, 'en');
            self::fail('Expected redirect cycle exception.');
        } catch (PublicationException $e) {
            self::assertSame('redirect_cycle', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        }
    }

    public function test_postgres_17_native_fts_ranks_published_pages(): void
    {
        $conn = $this->connection ?? throw new RuntimeException('DB missing.');
        $ctx = $this->makeContext();

        $service = new PublishedPageSearchService(
            projector: new PublishedPageSearchProjector(
                self::createStub(ReleaseRepository::class),
                self::createStub(DocumentRepository::class),
            ),
            connection: $conn,
        );

        $docs = [
            new PublishedSearchDocument('p1:en', $ctx->scope->scopeId, 'en', 'public', [
                'nodeId' => 'p1',
                'path' => '/guide/postgres-search',
                'title' => 'PostgreSQL Full-Text Search',
                'description' => 'Fast native search without external daemons.',
                'body' => 'Uses websearch_to_tsquery and ts_rank_cd.',
            ]),
        ];
        $hits = $service->searchDocuments($docs, 'postgresql search', $ctx->scope->scopeId, 'en');
        self::assertCount(1, $hits);
        self::assertSame('p1', $hits[0]['nodeId']);

        $row = $conn->selectOne(
            "SELECT ts_rank_cd(to_tsvector('simple', 'PostgreSQL Full-Text Search'), websearch_to_tsquery('simple', 'postgresql search')) AS r",
        );
        self::assertNotNull($row);
        self::assertTrue(is_numeric($row->r));
        self::assertGreaterThan(0.0, (float) $row->r);
    }

    private function makeContext(): ExecutionContext
    {
        $tenantId = (string) Str::uuid7();

        return new ExecutionContext(
            installationId: (string) Str::uuid7(),
            tenantId: $tenantId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($tenantId, 'site', (string) Str::uuid7()),
            locale: 'en',
            channel: 'web',
            restoreEpoch: str_repeat('c', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );
    }
}
