<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use Flex\Access\Contracts\AccessChecker;
use Flex\Content\Documents\DocumentManager;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Editing\DocumentDraftPatch;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\SaveDraft;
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

    public function test_preserves_unknown_fields_null_false_zero_empty_list_and_cas_replay(): void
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
        $created = $manager->create(
            ctx: $ctx,
            handle: $docVector['handle'],
            kind: NodeKind::Page,
            locale: $docVector['locale'],
            slug: $docVector['slug'],
            title: 'Доставка',
            seoMeta: $docVector['seo'],
            customAttrs: ['tier' => 'gold'],
            documentId: $docVector['documentId'],
        );

        $docId = (string) $created['documentId'];
        self::assertTrue(Str::isUuid($docId));

        // Verify GIN custom_attrs query works
        $ginHit = $conn->selectOne(
            "SELECT document_id FROM cms_document_variants WHERE custom_attrs @> '{\"tier\":\"gold\"}'::jsonb",
        );
        self::assertNotNull($ginHit);

        $gate = new \stdClass;
        $gate->allow = true;
        $checker = new class($gate) implements AccessChecker
        {
            public function __construct(private readonly \stdClass $state) {}

            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return (bool) $this->state->allow;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return (bool) $this->state->allow;
            }
        };
        $saver = SaveDraft::forConnection($conn, $checker);

        // Version 1: initial draft matching golden vector
        $r1 = $saver->saveDocument($ctx, new DocumentDraftPatch(
            documentId: $docId,
            locale: 'ru',
            expectedVersion: 0,
            operationKey: 'op-initial-1',
            patch: [
                'unknownPreservedField' => $docVector['unknownPreservedField'],
                'explicitNull' => $docVector['explicitNull'],
                'explicitFalse' => $docVector['explicitFalse'],
                'explicitZero' => $docVector['explicitZero'],
                'explicitEmptyList' => $docVector['explicitEmptyList'],
                'title' => 'Как получить заказ',
                'resettable' => 'initial-value',
            ],
        ), $principal);
        self::assertSame(1, $r1->version);
        self::assertFalse($r1->replayed);

        // Version 2: form updates title and resets `resettable`, WITHOUT touching unknown/null/false/0/[]
        $patch2 = new DocumentDraftPatch(
            documentId: $docId,
            locale: 'ru',
            expectedVersion: 1,
            operationKey: 'op-save-2',
            patch: [
                'title' => 'Обновлённая доставка',
                'explicitNull' => null,
            ],
            resetFields: ['resettable'],
        );
        $r2 = $saver->saveDocument($ctx, $patch2, $principal);
        self::assertSame(2, $r2->version);
        self::assertFalse($r2->replayed);
        self::assertSame('keep-me', $r2->document['unknownPreservedField']);
        self::assertArrayHasKey('explicitNull', $r2->document);
        self::assertNull($r2->document['explicitNull']);
        self::assertFalse($r2->document['explicitFalse']);
        self::assertSame(0, $r2->document['explicitZero']);
        self::assertSame([], $r2->document['explicitEmptyList']);
        self::assertArrayNotHasKey('resettable', $r2->document, 'reset must remove key, distinct from explicit null.');

        // Exact replay of op-save-2 returns same version (2) without incrementing!
        $replay = $saver->saveDocument($ctx, $patch2, $principal);
        self::assertSame(2, $replay->version);
        self::assertTrue($replay->replayed);

        // Same operation_key with mutated payload -> 409 idempotency_conflict
        try {
            $saver->saveDocument($ctx, new DocumentDraftPatch(
                documentId: $docId,
                locale: 'ru',
                expectedVersion: 1,
                operationKey: 'op-save-2',
                patch: ['title' => 'Mutated payload'],
            ), $principal);
            self::fail('Expected 409 idempotency_conflict.');
        } catch (ContentException $e) {
            self::assertSame('idempotency_conflict', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        }

        // Stale expectedVersion with new operation_key -> 409 version_conflict
        try {
            $saver->saveDocument($ctx, new DocumentDraftPatch(
                documentId: $docId,
                locale: 'ru',
                expectedVersion: 1,
                operationKey: 'op-stale-3',
                patch: ['title' => 'Stale tab'],
            ), $principal);
            self::fail('Expected 409 version_conflict.');
        } catch (ContentException $e) {
            self::assertSame('version_conflict', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        }

        // Revoked rights -> 403 forbidden
        $gate->allow = false;
        try {
            $saver->saveDocument($ctx, new DocumentDraftPatch(
                documentId: $docId,
                locale: 'ru',
                expectedVersion: 2,
                operationKey: 'op-denied-4',
                patch: ['title' => 'Unauthorized'],
            ), $principal);
            self::fail('Expected 403 forbidden.');
        } catch (ContentException $e) {
            self::assertSame('forbidden', $e->errorCode);
            self::assertSame(403, $e->httpStatus);
        }
        $gate->allow = true;

        // move & updateVariant & delete on unsealed document
        $parent = $manager->create($ctx, 'root-folder', NodeKind::Global, 'ru', 'root', 'Root');
        $manager->move($ctx, $docId, (string) $parent['documentId'], 10);
        $moved = $manager->findById($ctx, $docId);
        self::assertSame($parent['documentId'], $moved['parentId'] ?? null);
        self::assertSame(10, $moved['sortOrder'] ?? null);

        $manager->updateVariant($ctx, $docId, 'ru', 'delivery-v2', 'Доставка v2', ['index' => false], ['tier' => 'platinum'], 'in_review');
        $variant = $manager->findVariant($ctx, $docId, 'ru');
        self::assertSame('delivery-v2', $variant['slug'] ?? null);
        self::assertSame('in_review', $variant['status'] ?? null);

        $manager->delete($ctx, $docId);
        self::assertNull($manager->findById($ctx, $docId));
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
        return new class($userId) implements Principal
        {
            public function __construct(private readonly string $id) {}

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
