<?php

declare(strict_types=1);

namespace Tests\Feature\Publication;

use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\CollectReferences;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DocumentManager;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\ReferenceSet;
use FlexCMS\Content\Documents\Revision;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Editing\DocumentDraftPatch;
use FlexCMS\Content\Editing\RevisionRequest;
use FlexCMS\Content\Editing\SaveDraft;
use FlexCMS\Content\Editing\SealRevision;
use FlexCMS\Foundation\Audit\Contracts\AuditLogger;
use FlexCMS\Foundation\Audit\Data\AuditEntry;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\Enums\PrincipalType;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Kernel\Events\EventEnvelope;
use FlexCMS\Media\Usage\PlacementRepository;
use FlexCMS\Outbox\Contracts\EventPublisherInterface;
use FlexCMS\Outbox\Contracts\OutboxPublishReceipt;
use FlexCMS\Publication\CompareImpact;
use FlexCMS\Publication\Contracts\ReleaseRepository;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\ReleaseCandidate;
use FlexCMS\Publication\Data\ReleaseReceipt;
use FlexCMS\Publication\Data\RouteContribution;
use FlexCMS\Publication\Data\RouteContributions;
use FlexCMS\Publication\Internal\CandidateStore;
use FlexCMS\Publication\Internal\CanonicalJson;
use FlexCMS\Publication\Internal\ReleaseRows;
use FlexCMS\Publication\Internal\ScopeContext;
use FlexCMS\Publication\PublishRelease;
use FlexCMS\Publication\Queries\ResolvePage;
use FlexCMS\Publication\Routes\CompileRoutes;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use Packman\Schema\Laravel\PackmanMigration;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;
use Tests\Support\TestEnvironment;

abstract class PublicationTestCase extends TestCase
{
    protected const string INSTALL_ID = '01950000-0000-7000-8000-000000000001';

    protected const string TENANT_ID = '01950000-0000-7000-8000-000000000010';

    protected const string SITE_ID = '01950000-0000-7000-8000-000000000100';

    protected const string DOC_DELIVERY = '01950000-0000-7000-8000-000000001001';

    protected const string DOC_PROMO = '01950000-0000-7000-8000-000000001002';

    protected const string DOC_WEEKLY = '01950000-0000-7000-8000-000000001003';

    protected const string PLACEMENT_ID = '01950000-0000-7000-8000-000000005001';

    protected const string FILE_ID = '01950000-0000-7000-8000-000000006001';

    protected const string AUTHOR_ID = '01950000-0000-7000-8000-000000000099';

    protected string $schemaName = '';

    protected ?Container $previousContainer = null;

    protected ?ConnectionInterface $connection = null;

    protected ?Application $app = null;

    /** @var list<AuditEntry> */
    protected array $auditEntries = [];

    /** @var list<EventEnvelope> */
    protected array $outboxEnvelopes = [];

    protected bool $dropOutbox = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->schemaName = 'p07_pub_'.bin2hex(random_bytes(4));
        $this->auditEntries = [];
        $this->outboxEnvelopes = [];
        $this->dropOutbox = false;

        $app = new Application(dirname(__DIR__, 3));
        $this->app = $app;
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

        $root = dirname(__DIR__, 3);
        $this->runMigration($root.'/core/foundation/database/migrations/tenant/2026_10_01_010050_create_sys_audit_log.php');
        $this->runMigration($root.'/core/foundation/database/migrations/tenant/2026_10_01_010120_create_sys_outbox_events.php');
        $this->runMigration($root.'/packages/content/database/migrations/tenant/2026_12_30_000100_create_cms_content_tables.php');
        $this->runMigration($root.'/packages/media/database/migrations/2026_12_30_000100_create_cms_med_tables.php');
        $this->runMigration($root.'/packages/publication/database/migrations/tenant/2026_12_30_000200_create_pub_release_tables.php');

        $rows = new ReleaseRows($this->connection);
        $app->instance(ReleaseRepository::class, $rows);
        $app->instance(ReleaseRows::class, $rows);
    }

    protected function tearDown(): void
    {
        if ($this->schemaName !== '') {
            try {
                DB::statement('SET search_path TO public');
                DB::statement("DROP SCHEMA IF EXISTS {$this->schemaName} CASCADE");
            } catch (\Throwable) {
                // Ignore cleanup failure after intentional error tests.
            }
        }
        DB::disconnect();
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    protected function runMigration(string $path): void
    {
        $migration = require $path;
        if ($migration instanceof PackmanMigration && method_exists($migration, 'up')) {
            $migration->up();
        }
    }

    protected function conn(): ConnectionInterface
    {
        return $this->connection ?? throw new \LogicException('DB connection not initialized.');
    }

    protected function makeContext(
        string $installationId = self::INSTALL_ID,
        string $siteId = self::SITE_ID,
        string $locale = 'ru',
        ?string $epoch = null,
    ): ExecutionContext {
        return new ExecutionContext(
            installationId: $installationId,
            tenantId: self::TENANT_ID,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension(self::TENANT_ID, 'site', $siteId),
            locale: $locale,
            channel: 'web',
            restoreEpoch: $epoch ?? str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );
    }

    protected function makePrincipal(string $id = self::AUTHOR_ID): Principal
    {
        return new class($id) implements Principal
        {
            public function __construct(private readonly string $id) {}

            public function principalId(): string
            {
                return $this->id;
            }

            public function principalType(): PrincipalType
            {
                return PrincipalType::User;
            }

            public function authVersion(): int
            {
                return 1;
            }
        };
    }

    /**
     * @param  array<string, mixed>  $docArray
     * @return array{documentId: string, locale: string, revision: int, documentHash: string, referenceCount: int}
     */
    protected function createAndSeal(
        ExecutionContext $ctx,
        string $docId,
        string $handle,
        NodeKind $kind,
        string $slug,
        string $title,
        array $docArray,
        string $opKey,
    ): array {
        $conn = $this->conn();
        $manager = new DocumentManager($conn);
        if ($manager->findById($ctx, $docId) === null) {
            $manager->create($ctx, $handle, $kind, $ctx->locale, $slug, $title, documentId: $docId);
        }
        $saver = new SaveDraft($conn);
        $draftRow = $conn->table('cms_drafts')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->scope->scopeId)
            ->where('document_id', $docId)
            ->where('locale', $ctx->locale)
            ->first(['version']);
        $expectedVersion = is_object($draftRow) && property_exists($draftRow, 'version') && is_numeric($draftRow->version)
            ? (int) $draftRow->version
            : 0;

        $draft = $saver->handle($ctx, new DocumentDraftPatch(
            documentId: $docId,
            locale: $ctx->locale,
            expectedVersion: $expectedVersion,
            operationKey: $opKey,
            patch: $docArray,
        ), $this->makePrincipal());

        $sealer = new SealRevision($conn, new CollectReferences);

        return $sealer->handle($ctx, new RevisionRequest($docId, $ctx->locale, $draft->version, 'draft'), null, $this->makePrincipal());
    }

    protected function makeAuditLogger(): AuditLogger
    {
        $conn = $this->conn();
        $bucket = &$this->auditEntries;

        return new class($conn, $bucket) implements AuditLogger
        {
            /** @param list<AuditEntry> $entries */
            public function __construct(
                private readonly ConnectionInterface $conn,
                private array &$entries,
            ) {}

            public function record(AuditEntry $entry): void
            {
                $this->entries[] = $entry;
                $this->conn->table('sys_audit_log')->insert([
                    'id' => (string) Str::uuid7(),
                    'occurred_at' => $entry->occurredAt->format('Y-m-d H:i:s.uP'),
                    'actor_type' => $entry->actorType->value,
                    'actor_kind' => 'staff',
                    'actor_id' => $entry->actorId,
                    'entity_type' => $entry->entityType,
                    'entity_id' => $entry->entityId,
                    'action' => $entry->action,
                    'changes' => $entry->changes?->canonicalJson,
                    'context' => $entry->context?->canonicalJson ?? '{}',
                    'created_at' => $entry->occurredAt->format('Y-m-d H:i:s.uP'),
                ]);
            }
        };
    }

    protected function makeOutbox(): EventPublisherInterface
    {
        $bucket = &$this->outboxEnvelopes;
        $dropFlag = &$this->dropOutbox;

        return new class($bucket, $dropFlag) implements EventPublisherInterface
        {
            /** @param list<EventEnvelope> $envelopes */
            public function __construct(
                private array &$envelopes,
                private bool &$drop,
            ) {}

            public function publish(ConnectionInterface $db, EventEnvelope $envelope, array $consumers = []): OutboxPublishReceipt
            {
                if (! $this->drop) {
                    $this->envelopes[] = $envelope;
                }

                return new OutboxPublishReceipt(
                    eventId: $envelope->eventId,
                    createdAtRaw: $envelope->occurredAt->format(DATE_ATOM),
                    occurredAtMs: $envelope->occurredAt->getTimestamp() * 1000,
                    signaled: false,
                    consumers: $consumers,
                );
            }
        };
    }

    /**
     * @param  array<string, array<string, array{revision: int, document: array<string, mixed>, kind?: string, slug?: string, parentId?: ?string, seo?: array<string, mixed>}>>  $documents
     * @param  list<string>  $placements
     * @param  list<RouteContribution>  $routeContributions
     * @param  list<array{path: string, locale: string, owner: string, target: string}>  $goneEntries
     */
    protected function buildCandidate(
        ExecutionContext $ctx,
        int $releaseNo,
        ?int $baseReleaseNo,
        array $documents,
        array $placements = [],
        array $routeContributions = [],
        array $goneEntries = [],
        string $canonicalDomain = 'shop.test',
        string $purpose = 'publish',
        string $operationKey = 'op-rel',
    ): ReleaseCandidate {
        $compiler = new CompileRoutes;
        $docMap = [];
        $pageEntries = [];
        $revHashes = [];

        foreach ($documents as $docId => $locales) {
            foreach ($locales as $locale => $entry) {
                $docMap[strtolower($docId)][$locale] = $entry['revision'];
                $revHashes[strtolower($docId)][$locale] = hash('sha256', json_encode($entry['document'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                if (($entry['kind'] ?? 'page') === 'page') {
                    $pageEntries[strtolower($docId)][$locale] = [
                        'slug' => $entry['slug'] ?? 'delivery',
                        'parentId' => $entry['parentId'] ?? null,
                        'seo' => $entry['seo'] ?? ['index' => true],
                    ];
                }
            }
        }

        $routeMap = $compiler->compileDocumentRoutes($ctx, $pageEntries, new RouteContributions(
            releaseNo: $releaseNo,
            canonicalDomain: $canonicalDomain,
            entries: $routeContributions,
            goneEntries: $goneEntries,
            supportedLocales: ['ru', 'en'],
        ));

        $impact = (new CompareImpact(
            documentRows: $this->noopDocumentRepo(),
            collectReferences: new CollectReferences,
        ))->analyzeRelease(
            ctx: $ctx,
            beforeDocs: [],
            afterDocs: $documents,
            verifyMultiset: true,
            connection: $this->conn(),
            baseReleaseNo: $baseReleaseNo,
        );

        $manifest = Manifest::create(
            installationId: $ctx->installationId,
            siteId: $ctx->scope->scopeId,
            locale: $ctx->locale,
            releaseNo: $releaseNo,
            baseReleaseNo: $baseReleaseNo,
            release: 'b1',
            theme: 'agency',
            documents: $docMap,
            routes: $routeMap->entries,
            placements: $placements,
            canonicalDomain: $canonicalDomain,
        );

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $impactRef = 'impact-'.substr($impact->impactHash, 0, 16).'-r'.$releaseNo;
        $candidateId = 'manifest-'.substr($manifest->manifestHash, 0, 16).'-r'.$releaseNo;
        $inputHash = CanonicalJson::hash([
            'baseReleaseNo' => $baseReleaseNo,
            'operationKey' => $operationKey,
            'manifestHash' => $manifest->manifestHash,
        ]);

        return new ReleaseCandidate(
            candidateId: $candidateId,
            impactRef: $impactRef,
            scope: ScopeContext::from($ctx),
            ownerId: self::AUTHOR_ID,
            permissionVersion: str_repeat('b', 64),
            release: 'b1',
            theme: 'agency',
            baseReleaseNo: $baseReleaseNo,
            nextReleaseNo: $releaseNo,
            changeSet: new ChangeSet(
                baseGeneration: $baseReleaseNo,
                revisions: $docMap,
                purpose: $purpose,
                routeContributions: $routeContributions,
                goneEntries: $goneEntries,
                canonicalDomain: $canonicalDomain,
            ),
            manifest: $manifest,
            impact: $impact,
            routeMap: $routeMap,
            inputHash: $inputHash,
            preparedAt: $now,
            expiresAt: $now->modify('+10 minutes'),
            sessionId: 'test-session',
            revisionHashes: $revHashes,
        );
    }

    protected function makePublisher(?ConnectionInterface $conn = null): PublishRelease
    {
        $c = $conn ?? $this->conn();

        return new PublishRelease(
            releases: new ReleaseRows($c),
            compareImpact: new CompareImpact($this->noopDocumentRepo(), new CollectReferences),
            candidates: new CandidateStore(new CacheRepository(new ArrayStore)),
            eventPublisher: $this->makeOutbox(),
            placements: new PlacementRepository($c),
            auditLogger: $this->makeAuditLogger(),
        );
    }

    protected function makeResolver(?ConnectionInterface $conn = null): ResolvePage
    {
        return new ResolvePage(
            releases: new ReleaseRows($conn ?? $this->conn()),
        );
    }

    /**
     * @param  array<string, array<string, array{revision: int, document: array<string, mixed>, kind?: string, slug?: string, parentId?: ?string, seo?: array<string, mixed>}>>  $documents
     * @param  list<string>  $placements
     * @param  list<RouteContribution>  $routeContributions
     */
    protected function publishDocs(
        ExecutionContext $ctx,
        int $releaseNo,
        ?int $baseReleaseNo,
        array $documents,
        string $operationKey,
        array $placements = [],
        array $routeContributions = [],
        string $purpose = 'publish',
    ): ReleaseReceipt {
        $candidate = $this->buildCandidate(
            ctx: $ctx,
            releaseNo: $releaseNo,
            baseReleaseNo: $baseReleaseNo,
            documents: $documents,
            placements: $placements,
            routeContributions: $routeContributions,
            purpose: $purpose,
            operationKey: $operationKey,
        );

        return $this->makePublisher()->publishCandidate($ctx, $candidate, $operationKey, $this->makePrincipal());
    }

    protected function noopDocumentRepo(): DocumentRepository
    {
        return new class implements DocumentRepository
        {
            public function db(): ConnectionInterface
            {
                throw new \LogicException('Unused in v2 release path.');
            }

            public function read(ExecutionContext $scope, RevisionKey $key): Revision
            {
                throw new \LogicException('Unused in v2 release path.');
            }

            public function readDraft(ExecutionContext $scope, DocumentKey $key): ?DraftDocument
            {
                return null;
            }

            public function readReferences(ExecutionContext $scope, RevisionKey $key, ?NodeKind $kind = null): ReferenceSet
            {
                return new ReferenceSet([]);
            }

            public function incomingReferences(ExecutionContext $scope, string $kind, string $target, array $activeSet): array
            {
                return [];
            }

            public function sectionIds(ExecutionContext $scope): array
            {
                return [];
            }

            public function pageKeys(ExecutionContext $scope): array
            {
                return [];
            }

            public function latestRevisionNumber(ExecutionContext $scope, DocumentKey $key): int
            {
                return 0;
            }
        };
    }
}
