<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DocumentManager;
use Flex\Content\Documents\NewDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\ReferenceEntry;
use Flex\Content\Documents\ReferenceSet;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Internal\DocumentRows;
use Flex\Content\Models\Document;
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
use Tests\Support\SeedDocuments;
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

        $manager = new DocumentManager($conn);
        $manager->create($ctx, new NewDocument(handle: 'delivery', kind: NodeKind::Page, locale: 'ru', slug: 'delivery', title: 'Доставка', documentId: $docId));

        $seed = new SeedDocuments($conn);
        $collector = new CollectReferences;

        // Revision 1: duplicate section refs + nested image & ref
        $docV1 = [
            'format' => 1,
            'schemaVersion' => 1,
            'slug' => 'delivery',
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

        $rev1 = $seed->sealed($ctx, $docId, $docV1);
        self::assertSame(1, $rev1['revision']);
        self::assertSame(4, $rev1['referenceCount'], 'Expected 3 weekly refs + 1 file ref.');

        // Publication checks the same index by document handle or UUID for each revision.
        $rows = new DocumentRows($conn);
        $references = static fn (ExecutionContext $scope, RevisionKey $key): ReferenceSet => $rows->readReferences(
            $scope, [$key->document->nodeId => [$key->document->locale => $key->revision]],
        )[$key->document->nodeId][$key->document->locale];
        $revision = static fn (int $number): RevisionKey => new RevisionKey(new DocumentKey($ctx, $docId, 'ru'), $number);
        $expected1 = $collector->collectDocumentArray($docV1, "{$docId}/r1");
        self::assertTrue($expected1->equalsMultiset($references($ctx, $revision(1))));

        // Revision 2: remove `weekly` references completely. The index must keep both revisions apart.
        $rev2 = $seed->sealed($ctx, $docId, [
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
        ]);
        self::assertSame(2, $rev2['revision'], 'Revision numbers must be strictly monotonic.');
        self::assertSame(1, $rev2['referenceCount']);

        $weekly = static fn (int $number): int => count(array_filter(
            $references($ctx, $revision($number))->entries,
            static fn (ReferenceEntry $entry): bool => $entry->target === 'weekly',
        ));
        self::assertSame([3, 0], [$weekly(1), $weekly(2)]);

        foreach (['delivery', $docId] as $nodeId) {
            $key = new RevisionKey(new DocumentKey($ctx, $nodeId, 'ru'), 1);
            $indexed = $this->assertQueryCountAtMost(2, static fn (): ReferenceSet => $references($ctx, $key));
            self::assertInstanceOf(ReferenceSet::class, $indexed);
            self::assertTrue($expected1->equalsMultiset($indexed));
            self::assertSame([1, 2, 3, 4], array_column($indexed->entries, 'ordinal'));
            self::assertSame($nodeId.'/r1', $indexed->entries[0]->sourceKey);
        }
        $english = new RevisionKey(new DocumentKey($ctx, $docId, 'en'), 1);
        self::assertSame([], $references($ctx, $english)->entries);
        $missing = new RevisionKey(new DocumentKey($ctx, 'missing', 'ru'), 1);
        self::assertSame([], $references($ctx, $missing)->entries);

        $other = $this->makeContext($install, '01950000-0000-7000-8000-000000000101');
        // An older handle must not shadow the canonical UUID of a different document.
        $aliasId = '01950000-0000-7000-8000-000000001002';
        $manager->create($other, new NewDocument(handle: $docId, kind: NodeKind::Page, locale: 'ru', slug: 'another', title: 'Another', documentId: $aliasId));
        $manager->create($other, new NewDocument(handle: 'delivery', kind: NodeKind::Page, locale: 'ru', slug: 'delivery', title: 'Доставка', documentId: $docId));
        $foreign = new RevisionKey(new DocumentKey($other, 'delivery', 'ru'), 1);
        self::assertSame([], $references($other, $foreign)->entries);

        $alias = $docV1;
        $alias['slots']['main'] = [$docV1['slots']['main'][0]];
        foreach ([$aliasId => $alias, 'delivery' => $docV1] as $id => $body) {
            $seed->sealed($other, $id, $body);
        }
        $ambiguous = new RevisionKey(new DocumentKey($other, $docId, 'ru'), 1);
        $byAliasId = new RevisionKey(new DocumentKey($other, $aliasId, 'ru'), 1);
        self::assertSame(1, $references($other, $byAliasId)->count());
        self::assertSame(4, $references($other, $foreign)->count());
        self::assertSame([], $references($other, $ambiguous)->entries);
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
}
