<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use Flex\Access\Contracts\AccessChecker;
use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DocumentManager;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\ReferenceSet;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Editing\DocumentDraftPatch;
use Flex\Content\Editing\RevisionRequest;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Internal\DocumentRows;
use Flex\Content\Models\Document;
use Flex\Content\SaveDraft;
use Flex\Content\SealRevision;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Enums\PrincipalType;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Packman\Schema\Laravel\PackmanMigration;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;
use Tests\Support\AssertsQueryBudget;
use Tests\Support\TestEnvironment;

final class ReferenceMultisetTest extends TestCase
{
    use AssertsQueryBudget;

    private string $schemaName = '';

    private ?Container $previousContainer = null;

    private ?ConnectionInterface $connection = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->schemaName = 'p06_refs_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'));
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();

        $app->instance('db', $capsule->getDatabaseManager());
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $this->connection = $capsule->getConnection();
        DB::statement("CREATE SCHEMA {$this->schemaName}");
        DB::statement("SET search_path TO {$this->schemaName}");

        $migration = require dirname(__DIR__, 3).'/packages/content/database/migrations/tenant/2026_12_30_000100_create_cms_content_tables.php';
        if ($migration instanceof PackmanMigration && method_exists($migration, 'up')) {
            $migration->up();
        }
    }

    protected function tearDown(): void
    {
        if ($this->schemaName !== '') {
            DB::statement('SET search_path TO public');
            DB::statement("DROP SCHEMA IF EXISTS {$this->schemaName} CASCADE");
        }
        DB::disconnect();
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public function test_persisted_references_match_multiset_and_cte_isolates_revisions(): void
    {
        $conn = $this->connection ?? throw new \LogicException('No DB connection.');
        $install = '01950000-0000-7000-8000-000000000001';
        $site = '01950000-0000-7000-8000-000000000100';
        $docId = '01950000-0000-7000-8000-000000001001';
        $ctx = $this->makeContext($install, $site);
        $principal = $this->makePrincipal('01950000-0000-7000-8000-000000000099');

        $manager = new DocumentManager($conn);
        $manager->create($ctx, 'delivery', NodeKind::Page, 'ru', 'delivery', 'Доставка', documentId: $docId);

        $allowAll = new class implements AccessChecker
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
        $saver = SaveDraft::forConnection($conn, $allowAll);
        $collector = new CollectReferences;
        $sealer = SealRevision::forConnection($conn, $allowAll, $collector);

        // Revision 1: duplicate section refs + nested image & ref
        $docV1 = [
            'format' => 1,
            'schemaVersion' => 1,
            'slots' => [
                'main' => [
                    [
                        'instance' => 'weekly-a',
                        'type' => 'core.section-ref',
                        'schemaVersion' => 1,
                        'ref' => ['kind' => 'section', 'target' => 'weekly'],
                    ],
                    [
                        'instance' => 'weekly-b',
                        'type' => 'core.section-ref',
                        'schemaVersion' => 1,
                        'ref' => ['kind' => 'section', 'target' => 'weekly'],
                        'overrides' => [
                            'image' => ['fileRef' => '01950000-0000-7000-8000-000000005001', 'alt' => 'Banner'],
                        ],
                        'slots' => [
                            'inner' => [
                                [
                                    'instance' => 'nested-ref',
                                    'type' => 'core.section-ref',
                                    'schemaVersion' => 1,
                                    'ref' => ['kind' => 'section', 'target' => 'weekly'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $d1 = $saver->saveDocument($ctx, new DocumentDraftPatch($docId, 'ru', 0, 'op-r1', $docV1), $principal);
        $rev1 = $sealer->sealDocument($ctx, new RevisionRequest($docId, 'ru', $d1->version, 'draft'), $principal);
        self::assertSame(1, $rev1['revision']);
        self::assertSame(4, $rev1['referenceCount'], 'Expected 3 weekly refs + 1 file ref.');

        $expected1 = $collector->collectDocumentArray($docV1, "{$docId}/r1");
        $persisted1 = $sealer->readReferences($ctx, $docId, 'ru', 1);
        self::assertTrue($expected1->equalsMultiset($persisted1));

        // Fault injection: dropping a duplicate reference must roll back revision + references!
        try {
            $sealer->sealDocument(
                $ctx,
                new RevisionRequest($docId, 'ru', $d1->version, 'fault-test'),
                $principal,
                static fn (ReferenceSet $refs): ReferenceSet => new ReferenceSet(array_slice($refs->entries, 0, -1)),
            );
            self::fail('Expected reference_multiset_mismatch.');
        } catch (ContentException $e) {
            self::assertSame('reference_multiset_mismatch', $e->errorCode);
        }
        self::assertSame(1, $conn->table('cms_revisions')->count(), 'Failed revision must roll back cleanly.');

        // Revision 2: remove `weekly` references completely; incomingReferences CTE must isolate r1 vs r2!
        $d2 = $saver->saveDocument($ctx, new DocumentDraftPatch($docId, 'ru', $d1->version, 'op-r2', [
            'slots' => [
                'main' => [
                    [
                        'instance' => 'only-file',
                        'type' => 'core.text-media',
                        'schemaVersion' => 1,
                        'overrides' => [
                            'image' => ['fileRef' => '01950000-0000-7000-8000-000000005002', 'alt' => 'New'],
                        ],
                    ],
                ],
            ],
        ]), $principal);
        $rev2 = $sealer->sealDocument($ctx, new RevisionRequest($docId, 'ru', $d2->version, 'draft'), $principal);
        self::assertSame(2, $rev2['revision'], 'Revision numbers must be strictly monotonic.');
        self::assertSame(1, $rev2['referenceCount']);

        // CTE query for r1 sees all 3 occurrences of `weekly`
        $r1Hits = $sealer->incomingReferences($ctx, 'section', 'weekly', [
            ['document_id' => $docId, 'locale' => 'ru', 'revision' => 1],
        ]);
        self::assertCount(3, $r1Hits);

        // CTE query for r2 sees 0 occurrences of `weekly` (no leakage from r1!)
        $r2Hits = $sealer->incomingReferences($ctx, 'section', 'weekly', [
            ['document_id' => $docId, 'locale' => 'ru', 'revision' => 2],
        ]);
        self::assertCount(0, $r2Hits);

        // Publication checks the same index by document handle or UUID for each revision.
        $rows = new DocumentRows($conn);
        foreach (['delivery', $docId] as $nodeId) {
            $key = new RevisionKey(new DocumentKey($ctx, $nodeId, 'ru'), 1);
            $indexed = $this->assertQueryCountAtMost(1, static fn (): ReferenceSet => $rows->readReferences($ctx, $key));
            self::assertInstanceOf(ReferenceSet::class, $indexed);
            self::assertTrue($expected1->equalsMultiset($indexed));
            self::assertSame([1, 2, 3, 4], array_column($indexed->entries, 'ordinal'));
            self::assertSame($nodeId.'/r1', $indexed->entries[0]->sourceKey);
        }
        $english = new RevisionKey(new DocumentKey($ctx, $docId, 'en'), 1);
        self::assertSame([], $rows->readReferences($ctx, $english)->entries);
        $missing = new RevisionKey(new DocumentKey($ctx, 'missing', 'ru'), 1);
        self::assertSame([], $rows->readReferences($ctx, $missing)->entries);

        $other = $this->makeContext($install, '01950000-0000-7000-8000-000000000101');
        // An older handle must not shadow the canonical UUID of a different document.
        $aliasId = '01950000-0000-7000-8000-000000001002';
        $manager->create($other, $docId, NodeKind::Page, 'ru', 'another', 'Another', documentId: $aliasId);
        $manager->create($other, 'delivery', NodeKind::Page, 'ru', 'delivery', 'Доставка', documentId: $docId);
        $foreign = new RevisionKey(new DocumentKey($other, 'delivery', 'ru'), 1);
        self::assertSame([], $rows->readReferences($other, $foreign)->entries);

        $alias = $docV1;
        $alias['slots']['main'] = [$docV1['slots']['main'][0]];
        foreach ([$aliasId => $alias, $docId => $docV1] as $id => $body) {
            $saved = $saver->saveDocument($other, new DocumentDraftPatch($id, 'ru', 0, 'create-'.$id, $body), $principal);
            $sealer->sealDocument($other, new RevisionRequest($id, 'ru', $saved->version, 'draft'), $principal);
        }
        $ambiguous = new RevisionKey(new DocumentKey($other, $docId, 'ru'), 1);
        $byAliasId = new RevisionKey(new DocumentKey($other, $aliasId, 'ru'), 1);
        self::assertSame(1, $rows->readReferences($other, $byAliasId)->count());
        self::assertSame(4, $rows->readReferences($other, $foreign)->count());
        self::assertSame([], $rows->readReferences($other, $ambiguous)->entries);
        self::assertNull($rows->findNode($other, $docId));

        $route = new EloquentBuilder($conn->table('cms_documents')
            ->where('installation_id', $install)
            ->where('site_id', $other->scope->scopeId));
        $model = new Document;
        self::assertNull($model->resolveRouteBindingQuery(clone $route, $docId)->getQuery()->first());
        self::assertSame($aliasId, $model->resolveRouteBindingQuery(clone $route, $aliasId)->getQuery()->value('document_id'));
        self::assertSame($docId, $model->resolveRouteBindingQuery(clone $route, 'delivery')->getQuery()->value('document_id'));
    }

    private function makeContext(string $installationId, string $siteId): ExecutionContext
    {
        $tenantId = '01950000-0000-7000-8000-000000000010';

        return new ExecutionContext(
            installationId: $installationId,
            tenantId: $tenantId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($tenantId, 'site', $siteId),
            locale: 'ru',
            channel: 'admin',
            restoreEpoch: '0000000000000000000000000000000000000000000000000000000000000001',
            appId: '01950000-0000-7000-8000-000000000002',
        );
    }

    private function makePrincipal(string $userId): Principal
    {
        return new readonly class($userId) implements Principal
        {
            public function __construct(private string $id) {}

            public function principalType(): PrincipalType
            {
                return PrincipalType::User;
            }

            public function principalId(): string
            {
                return $this->id;
            }
        };
    }
}
