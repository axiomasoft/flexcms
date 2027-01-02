<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use Flex\Access\Contracts\AccessChecker;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DocumentManager;
use Flex\Content\Documents\DocumentVariantUpdate;
use Flex\Content\Documents\NewDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\PageBody;
use Flex\Content\Editing\PageSeoPatch;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Internal\ContentAuthorizer;
use Flex\Content\Internal\DocumentRows;
use Flex\Content\SavePageSeo;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Enums\PrincipalType;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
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
use Tests\Support\SeedDocuments;
use Tests\Support\TestEnvironment;

final class DraftRoundTripTest extends TestCase
{
    private string $schemaName = '';

    private ?Container $previousContainer = null;

    private ?ConnectionInterface $connection = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->schemaName = 'p06_draft_'.bin2hex(random_bytes(4));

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

    public function test_seo_keeps_the_other_fields_and_follows_cas_replay_and_rights(): void
    {
        $conn = $this->connection ?? throw new \LogicException('No DB connection.');
        $vector = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3).'/tests/Fixtures/golden-vectors/document-and-release.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $docVector = $vector['document'];

        $ctx = $this->makeContext($docVector['installationId'], $docVector['siteId']);
        $principal = $this->makePrincipal('01950000-0000-7000-8000-000000000099');
        $manager = new DocumentManager($conn);
        $created = $manager->create($ctx, new NewDocument(
            handle: $docVector['handle'],
            kind: NodeKind::Page,
            locale: $docVector['locale'],
            slug: $docVector['slug'],
            title: 'Доставка',
            seoMeta: $docVector['seo'],
            customAttrs: ['tier' => 'gold'],
            documentId: $docVector['documentId'],
        ));

        $docId = (string) $created['documentId'];
        self::assertTrue(Str::isUuid($docId));

        // Verify GIN custom_attrs query works
        $ginHit = $conn->selectOne(
            "SELECT document_id FROM cms_document_variants WHERE custom_attrs @> '{\"tier\":\"gold\"}'::jsonb",
        );
        self::assertNotNull($ginHit);

        $gate = new \stdClass;
        $gate->allow = true;
        $checker = new readonly class($gate) implements AccessChecker
        {
            public function __construct(private \stdClass $state) {}

            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return (bool) $this->state->allow;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return (bool) $this->state->allow;
            }
        };
        $rows = new DocumentRows($conn);
        $saver = new SavePageSeo($rows, new ContentAuthorizer($checker));
        $before = (new SeedDocuments($conn))->draft($ctx, $docId, array_intersect_key($docVector, ['slug' => 1, 'seo' => 1, 'slots' => 1]));
        $patch = static fn (int $version, string $key, ?string $title): PageSeoPatch => new PageSeoPatch($docId, $docId, 'ru', $version, $key, ['title' => $title, 'description' => null]);

        $saved = $saver->handle($ctx, $principal, $patch(1, 'op-save-2', 'Обновлённая доставка'));
        self::assertSame(2, $saved->version);
        self::assertInstanceOf(PageBody::class, $saved->body);
        self::assertEquals(['seo' => $saved->body->seo] + $before->body->toArray(), $saved->body->toArray());
        self::assertEquals(['title' => 'Обновлённая доставка', 'description' => null] + $docVector['seo'], $saved->body->seo);

        // An exact replay returns the accepted version.
        self::assertSame(2, $saver->handle($ctx, $principal, $patch(1, 'op-save-2', 'Обновлённая доставка'))->version);

        foreach ([
            ['idempotency_conflict', 409, $patch(1, 'op-save-2', 'Mutated payload')],
            ['version_conflict', 409, $patch(1, 'op-stale-3', 'Stale tab')],
            ['forbidden', 403, $patch(2, 'op-denied-4', 'Unauthorized')],
        ] as [$code, $status, $rejected]) {
            $gate->allow = $code !== 'forbidden';
            try {
                $saver->handle($ctx, $principal, $rejected);
                self::fail("Expected {$code}.");
            } catch (ContentException $e) {
                self::assertSame([$code, $status], [$e->errorCode, $e->httpStatus]);
            }
            self::assertSame(2, $rows->readDraft($ctx, new DocumentKey($ctx, $docId, 'ru'))?->version);
        }
        $gate->allow = true;

        // move & updateVariant & delete on unsealed document
        $parent = $manager->create($ctx, new NewDocument(handle: 'root-folder', kind: NodeKind::Global, locale: 'ru', slug: 'root', title: 'Root'));
        $manager->move($ctx, $docId, (string) $parent['documentId'], 10);
        $moved = $manager->findById($ctx, $docId);
        self::assertSame($parent['documentId'], $moved['parentId'] ?? null);
        self::assertSame(10, $moved['sortOrder'] ?? null);

        $manager->updateVariant($ctx, $docId, new DocumentVariantUpdate(
            locale: 'ru',
            slug: 'delivery-v2',
            title: 'Доставка v2',
            seoMeta: ['index' => false],
            customAttrs: ['tier' => 'platinum'],
            status: 'in_review',
        ));
        $variant = $manager->findVariant($ctx, $docId, 'ru');
        self::assertSame('delivery-v2', $variant['slug'] ?? null);
        self::assertSame('in_review', $variant['status'] ?? null);

        $manager->delete($ctx, $docId);
        self::assertNull($manager->findById($ctx, $docId));
    }

    public function test_seo_rejects_overlong_operation_key_and_allows_save_after_discard(): void
    {
        $conn = $this->connection ?? throw new \LogicException('No DB connection.');
        $ctx = $this->makeContext('01950000-0000-7000-8000-000000000001', '01950000-0000-7000-8000-000000000003');
        $principal = $this->makePrincipal('01950000-0000-7000-8000-000000000099');
        $manager = new DocumentManager($conn);
        $created = $manager->create($ctx, new NewDocument(
            handle: 'seo-discard',
            kind: NodeKind::Page,
            locale: 'ru',
            slug: 'seo-discard',
            title: 'SEO Discard',
        ));
        $docId = (string) $created['documentId'];

        $seed = new SeedDocuments($conn, $principal->principalId());
        $seed->sealed($ctx, $docId, [
            'format' => 1,
            'schemaVersion' => 1,
            'slug' => 'seo-discard',
            'seo' => ['title' => 'Initial'],
            'slots' => [],
        ], 'seo-discard-seed');

        $rows = new DocumentRows($conn);
        $checker = new readonly class implements AccessChecker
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
        $seo = new SavePageSeo($rows, new ContentAuthorizer($checker));

        try {
            $seo->handle($ctx, $principal, new PageSeoPatch(
                nodeId: $docId,
                documentId: $docId,
                locale: 'ru',
                expectedVersion: 0,
                operationKey: str_repeat('k', 129),
                fields: ['title' => 'Too Long'],
            ));
            self::fail('Expected 422 for >128 byte operationKey.');
        } catch (ContentException $e) {
            self::assertSame('invalid_operation_key', $e->errorCode);
            self::assertSame(422, $e->httpStatus);
        }

        $first = $seo->handle($ctx, $principal, new PageSeoPatch(
            nodeId: $docId,
            documentId: $docId,
            locale: 'ru',
            expectedVersion: 1,
            operationKey: 'seo-op-1',
            fields: ['title' => 'Draft Title'],
        ));
        self::assertSame(2, $first->version);

        $key = new DocumentKey($ctx, $docId, 'ru');
        $rows->discardDraft($ctx, $key, 2, $principal->principalId(), 'seo-discard-op', str_repeat('a', 64));

        // After discard, logical version is 0 again; saving with expectedVersion=0 continues the sealed revision.
        $afterDiscard = $seo->handle($ctx, $principal, new PageSeoPatch(
            nodeId: $docId,
            documentId: $docId,
            locale: 'ru',
            expectedVersion: 0,
            operationKey: 'seo-op-2',
            fields: ['title' => 'After Discard'],
        ));
        self::assertSame(4, $afterDiscard->version);
        self::assertInstanceOf(PageBody::class, $afterDiscard->body);
        self::assertSame('After Discard', $afterDiscard->body->seo['title'] ?? null);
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
