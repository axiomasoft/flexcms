<?php

declare(strict_types=1);

namespace Tests\Feature\Publication;

use Flex\Access\Contracts\AccessChecker;
use Flex\Blocks\BlocksModule;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DocumentManager;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\ReferenceSet;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Editing\DocumentDraftPatch;
use Flex\Content\Editing\RevisionRequest;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\SaveDraft;
use Flex\Content\SealRevision;
use Flex\Foundation\Audit\Contracts\AuditLogger;
use Flex\Foundation\Audit\Data\AuditEntry;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Enums\PrincipalType;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Kernel\Events\EventEnvelope;
use Flex\Media\Usage\PlacementRepository;
use Flex\Outbox\Contracts\EventPublisherInterface;
use Flex\Outbox\Contracts\OutboxPublishReceipt;
use Flex\Publication\CompareImpact;
use Flex\Publication\Contracts\PublishReleaseObserver;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\ChangeSet;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\PublishInput;
use Flex\Publication\Data\ReleaseCandidate;
use Flex\Publication\Data\ReleaseReceipt;
use Flex\Publication\Data\RouteContribution;
use Flex\Publication\Data\RouteContributions;
use Flex\Publication\Internal\CandidateStore;
use Flex\Publication\Internal\PublicationAuthorizer;
use Flex\Publication\Internal\ReleaseRows;
use Flex\Publication\PrepareRelease;
use Flex\Publication\PublishRelease;
use Flex\Publication\Queries\ResolvePage;
use Flex\Publication\Routes\CompileRoutes;
use Flex\Render\CompileBlocks;
use Flex\Render\Data\BlockPackageSource;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Data\ThemeplyOptions;
use Flex\Render\Enums\BlockProfile;
use Flex\Render\Release\BlockReleases;
use Flex\Render\Release\BlockSources;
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

    protected ?CandidateStore $candidateStore = null;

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
        $this->candidateStore = new CandidateStore(new CacheRepository(new ArrayStore));
        $app->instance(ReleaseRepository::class, $rows);
        $app->instance(ReleaseRows::class, $rows);
        $app->instance(CandidateStore::class, $this->candidateStore);
    }

    protected function tearDown(): void
    {
        $this->candidateStore = null;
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

    protected function makeAccessChecker(): AccessChecker
    {
        return new class implements AccessChecker
        {
            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return true;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return true;
            }
        };
    }

    protected function makeAuthorizer(): PublicationAuthorizer
    {
        return new PublicationAuthorizer($this->makeAccessChecker());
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
        $saver = SaveDraft::forConnection($conn, $this->makeAccessChecker());
        $draftRow = $conn->table('cms_drafts')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->scope->scopeId)
            ->where('document_id', $docId)
            ->where('locale', $ctx->locale)
            ->first(['version']);
        $expectedVersion = is_object($draftRow) && property_exists($draftRow, 'version') && is_numeric($draftRow->version)
            ? (int) $draftRow->version
            : 0;

        $draft = $saver->saveDocument($ctx, new DocumentDraftPatch(
            documentId: $docId,
            locale: $ctx->locale,
            expectedVersion: $expectedVersion,
            operationKey: $opKey,
            patch: $docArray,
        ), $this->makePrincipal());

        $sealer = SealRevision::forConnection($conn, $this->makeAccessChecker(), new CollectReferences);

        return $sealer->sealDocument($ctx, new RevisionRequest($docId, $ctx->locale, $draft->version, 'draft'), $this->makePrincipal());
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
        $inputHash = PrepareRelease::computeInputHash(
            scope: $ctx,
            purpose: $purpose,
            baseReleaseNo: $baseReleaseNo,
            revisions: $docMap,
            impactRef: $impactRef,
            manifestRef: $candidateId,
        );
        $permVersion = $this->makeAuthorizer()->snapshotPermissionVersion(
            $ctx,
            $this->makePrincipal(),
            $purpose === 'extension_fallback' ? 'extensions_disable' : 'publish',
        );

        $candidate = new ReleaseCandidate(
            candidateId: $candidateId,
            impactRef: $impactRef,
            scope: $ctx,
            ownerId: self::AUTHOR_ID,
            permissionVersion: $permVersion,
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

        $this->candidateStore?->put($candidate);

        return $candidate;
    }

    protected function makePublisher(?ConnectionInterface $conn = null, ?PublishReleaseObserver $observer = null): PublishRelease
    {
        $c = $conn ?? $this->conn();

        return new PublishRelease(
            releases: new ReleaseRows($c),
            authorizer: $this->makeAuthorizer(),
            compareImpact: new CompareImpact($this->noopDocumentRepo(), new CollectReferences),
            candidates: $this->candidateStore ?? new CandidateStore(new CacheRepository(new ArrayStore)),
            eventPublisher: $this->makeOutbox(),
            placements: new PlacementRepository($c),
            auditLogger: $this->makeAuditLogger(),
            observer: $observer,
        );
    }

    private static ?BlockRegistry $compiledRegistry = null;

    private static string $compiledRegistryDir = '';

    protected function compiledBlockRegistry(): BlockRegistry
    {
        if (self::$compiledRegistry instanceof BlockRegistry) {
            return self::$compiledRegistry;
        }

        $root = dirname(__DIR__, 3);
        $dir = sys_get_temp_dir().'/flexcms_pub_blocks_'.bin2hex(random_bytes(5));
        self::$compiledRegistryDir = $dir;
        $releases = new BlockReleases($dir.'/releases', $dir.'/views', $dir.'/assets', basePath: $root);
        $blocksPkg = new BlockPackageSource(
            manifest: (new BlocksModule)->manifest(),
            root: $root.'/packages/blocks',
            namespacePrefix: 'Flex\\Blocks\\',
        );
        $sources = new BlockSources(
            packages: [$blocksPkg],
            themes: [$root.'/themes/agency', $root.'/themes/showcase'],
            studio: [],
        );

        $themeplyPath = $root.'/extra/vendors/themeply/packages/css';
        self::$compiledRegistry = $releases->compile(
            new CompileBlocks,
            $sources,
            'b1',
            BlockProfile::Agency,
            new ThemeplyOptions(
                path: $themeplyPath,
                export: './reset.css',
                sourceSha256: 'df5408f98f9458ff32f3aa7744876b642c17b33909ac2272d6ed7d38401af3de',
                commit: 'cd643b9987e0d7e1d6b18907e7c7459954d9b4b6',
                lock: 'bfd0f6a0db77cbfaeb644577e2ef2f71b5349f93c3d43e5b12cbbb82c0cda73a',
                variants: ['cms' => '#195354', 'studio' => '#3642aa', 'agency' => '#3642aa', 'store' => '#653925'],
            ),
        );

        return self::$compiledRegistry;
    }

    protected function makeDocumentRepository(?ConnectionInterface $conn = null): DocumentRepository
    {
        $c = $conn ?? $this->conn();

        return new class($c) implements DocumentRepository
        {
            public function __construct(private readonly ConnectionInterface $conn) {}

            public function pageKeys(ExecutionContext $scope): array
            {
                return [];
            }

            public function sectionIds(ExecutionContext $scope): array
            {
                return [];
            }

            public function read(ExecutionContext $scope, RevisionKey $key): Revision
            {
                $row = $this->conn->table('cms_revisions')
                    ->where('installation_id', $scope->installationId)
                    ->where('site_id', $scope->scope->scopeId)
                    ->where('document_id', strtolower($key->document->nodeId))
                    ->where('locale', $key->document->locale)
                    ->where('revision', $key->revision)
                    ->first();
                if (! is_object($row)) {
                    throw new ContentException('hidden', 404, "Revision {$key->revision} not found for '{$key->document->nodeId}'.");
                }

                $raw = property_exists($row, 'document') && is_string($row->document) ? $row->document : '{}';
                $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
                /** @var array<string, mixed> $doc */
                $doc = is_array($decoded) ? $decoded : [];

                return new Revision(
                    key: $key,
                    format: property_exists($row, 'format') && is_numeric($row->format) ? (int) $row->format : 1,
                    schemaVersion: property_exists($row, 'schema_version') && is_numeric($row->schema_version) ? (int) $row->schema_version : 1,
                    kind: NodeKind::Page,
                    body: PageBody::fromArray([
                        'parentId' => is_string($doc['parentId'] ?? null) ? $doc['parentId'] : null,
                        'slug' => is_string($doc['slug'] ?? null) ? $doc['slug'] : 'page',
                        'seo' => is_array($doc['seo'] ?? null) ? $doc['seo'] : [],
                        'slots' => is_array($doc['slots'] ?? null) ? $doc['slots'] : [],
                    ]),
                    authorId: property_exists($row, 'author_id') && is_string($row->author_id) ? $row->author_id : '',
                    source: property_exists($row, 'source') && is_string($row->source) ? $row->source : 'draft',
                    documentHash: property_exists($row, 'document_hash') && is_string($row->document_hash) ? $row->document_hash : '',
                    createdAt: new \DateTimeImmutable(property_exists($row, 'created_at') && is_string($row->created_at) ? $row->created_at : 'now'),
                );
            }

            public function readDraft(ExecutionContext $scope, DocumentKey $key): ?DraftDocument
            {
                return null;
            }

            public function latestRevisionNumber(ExecutionContext $scope, DocumentKey $key): int
            {
                return 0;
            }

            public function readReferences(ExecutionContext $scope, RevisionKey $key, NodeKind $kind = NodeKind::Page): ReferenceSet
            {
                return new ReferenceSet;
            }
        };
    }

    protected function makeResolver(
        ?ConnectionInterface $conn = null,
        ?PublicationAuthorizer $authorizer = null,
        ?ReleaseRepository $releases = null,
    ): ResolvePage {
        $c = $conn ?? $this->conn();

        return new ResolvePage(
            releases: $releases ?? new ReleaseRows($c),
            authorizer: $authorizer ?? $this->makeAuthorizer(),
            documentRows: $this->makeDocumentRepository($c),
            registry: $this->compiledBlockRegistry(),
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

        return $this->makePublisher()->handle($ctx, $this->makePrincipal(), PublishInput::fromCandidate($candidate, $operationKey));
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
