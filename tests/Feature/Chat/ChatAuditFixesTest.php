<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use AzGuard\Filament\Concerns\AuthorizesResource;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelView;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\SendMessageResult;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\SpaceView;
use Chatom\Support\Data\Page;
use DateTimeImmutable;
use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Principal;
use Flex\Chat\ChatManager;
use Flex\Chat\ChatModule;
use Flex\Chat\Contracts\ChatGateway;
use Flex\Chat\Data\ChatomTables;
use Flex\Chat\Filament\ChatSpaceResource;
use Flex\Chat\Schema\ChatomMigrationResolver;
use Flex\Chat\SiteSpaceRepository;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\Principal as PrincipalContract;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ExecutionContextRunner;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Schema\Contracts\VendorMigrationResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;
use Tests\Support\TestEnvironment;

/**
 * J09 chat regression tests verifying all 3 P10 audit fixes + ChatomMigrationResolver.
 */
final class ChatAuditFixesTest extends TestCase
{
    private const string INSTALL_ID = '01950000-0000-7000-8000-000000000001';

    private const string TENANT_ID = '01950000-0000-7000-8000-000000000010';

    private const string SITE_ID = '01950000-0000-7000-8000-000000000100';

    private string $schemaName = '';

    private ?Container $previousContainer = null;

    private ?ConnectionInterface $connection = null;

    private ConnectionResolverInterface $connections;

    private ?Application $app = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->schemaName = 'p10_cht_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $this->app = $app;
        $app->singleton('config', static fn (): Repository => new Repository([]));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'));
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();

        $app->instance('db', $capsule->getDatabaseManager());
        $app->instance('db.schema', $capsule->getConnection()->getSchemaBuilder());
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $this->connections = $capsule->getDatabaseManager();
        $this->connection = $capsule->getConnection();
        DB::statement("CREATE SCHEMA {$this->schemaName}");
        DB::statement("SET search_path TO {$this->schemaName}");

        /** @var object $migration */
        $migration = require dirname(__DIR__, 3).'/packages/chat/database/migrations/2026_12_26_000100_create_cht_site_spaces.php';
        if (method_exists($migration, 'up')) {
            $migration->up();
        }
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

    public function test_bug1_bind_space_supplies_not_null_id_and_chatom_space_id_inside_execution_context_runner(): void
    {
        $holder = new ContextStateHolder;
        $runner = new ExecutionContextRunner($holder);
        $repo = new SiteSpaceRepository($runner, $this->connections);
        $ctx = $this->context();

        $spaceKey = $repo->bindSpace(
            context: $ctx,
            spaceKey: 'cht-site-main',
            chatomSpaceId: 'chatom-space-001',
            subjectType: 'order',
            subjectId: 'ord-42',
        );
        self::assertSame('cht-site-main', $spaceKey);

        $row = DB::table('cht_site_spaces')->first();
        self::assertNotNull($row);
        self::assertIsString($row->id);
        self::assertTrue(Str::isUuid($row->id));
        self::assertSame('chatom-space-001', $row->chatom_space_id);
        self::assertSame('cht-site-main', $row->space_key);
        self::assertSame('active', $row->status);
        self::assertIsString($row->created_at);
        $createdAt = $row->created_at;

        // Re-binding updates chatom_space_id while preserving id & created_at.
        $repo->bindSpace(
            context: $ctx,
            spaceKey: 'cht-site-main',
            chatomSpaceId: 'chatom-space-002',
            subjectType: 'order',
            subjectId: 'ord-42',
        );
        $updated = DB::table('cht_site_spaces')->first();
        self::assertNotNull($updated);
        self::assertIsString($updated->id);
        self::assertSame($row->id, $updated->id);
        self::assertSame('chatom-space-002', $updated->chatom_space_id);
        self::assertIsString($updated->created_at);
        self::assertSame($createdAt, $updated->created_at);

        // Empty chatom_space_id rejected both at PHP boundary and PostgreSQL CHECK constraint.
        try {
            $repo->bindSpace($ctx, 'cht-bad', '');
            self::fail('Expected InvalidArgumentException for empty chatom_space_id.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('chatom_space_id_required', $e->getMessage());
        }

        $this->expectException(QueryException::class);
        DB::table('cht_site_spaces')->insert([
            'id' => Str::uuid7()->toString(),
            'installation_id' => self::INSTALL_ID,
            'account_id' => self::TENANT_ID,
            'site_id' => self::SITE_ID,
            'space_key' => 'cht-ck',
            'chatom_space_id' => '',
            'subject_type' => '',
            'subject_id' => '',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_bug2_and_bug3_chat_space_resource_uses_chat_manager_and_separates_read_write_permissions(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/packages/chat/src/Filament/ChatSpaceResource.php');
        self::assertStringNotContainsString('SiteChatChannelService', $source);
        self::assertStringContainsString('ChatManager', $source);
        self::assertArrayHasKey(AuthorizesResource::class, class_uses_recursive(ChatSpaceResource::class));

        $app = $this->app ?? throw new \LogicException;
        $reader = Principal::staff('reader-1', self::TENANT_ID);
        $writer = Principal::staff('writer-1', self::TENANT_ID);

        $checker = new class implements AccessChecker
        {
            public function allowed(PrincipalContract $p, string $entityKey, string $action): bool
            {
                if ($entityKey !== ChatModule::SPACE_ENTITY) {
                    return false;
                }
                if ($p->principalId() === 'reader-1') {
                    return $action === 'chat.read';
                }

                return $p->principalId() === 'writer-1' && in_array($action, ['chat.read', 'chat.write'], true);
            }

            public function canOnRecord(PrincipalContract $p, string $action, object $record): bool
            {
                return false;
            }
        };
        $app->instance(AccessChecker::class, $checker);

        $gateway = new StubChatGateway;
        $manager = new ChatManager($gateway, new SiteSpaceRepository(new ExecutionContextRunner(new ContextStateHolder), $this->connections), $checker);
        $ctx = $this->context();
        $actor = ActorRef::of('staff', 'reader-1');

        // Reader with ONLY chat.read can list threads and read history, but gets 403 on write!
        $page = $manager->listThreads($ctx, $reader, $actor);
        self::assertCount(0, $page->items);

        $app->instance('auth', new class($reader)
        {
            public function __construct(private readonly PrincipalContract $user) {}

            public function guard(?string $name = null): object
            {
                return new class($this->user)
                {
                    public function __construct(private readonly PrincipalContract $user) {}

                    public function user(): PrincipalContract
                    {
                        return $this->user;
                    }
                };
            }
        });
        self::assertFalse(ChatSpaceResource::canWrite());

        try {
            $manager->openThread($ctx, $reader, 'support', 't-1', 'Help', createdBy: $actor);
            self::fail('Expected 403 AuthorizationException for reader opening thread.');
        } catch (AuthorizationException $e) {
            self::assertSame(403, $e->getCode());
        }

        try {
            $manager->sendMessage($ctx, $reader, 'chan-1', $actor, 'Reply');
            self::fail('Expected 403 AuthorizationException for reader sending reply.');
        } catch (AuthorizationException $e) {
            self::assertSame(403, $e->getCode());
        }

        // Writer with chat.write succeeds!
        $channel = $manager->openThread($ctx, $writer, 'support', 't-1', 'Help', createdBy: $actor);
        self::assertSame('chan-1', $channel->id->value);
        $sent = $manager->sendMessage($ctx, $writer, $channel->id->value, $actor, 'Reply');
        self::assertSame('msg-1', $sent->message->id->value);
    }

    public function test_chatom_migration_resolver_handles_step_migration_table_names(): void
    {
        $resolver = new ChatomMigrationResolver(ChatomTables::fromArray([
            'table_prefix' => 'chatom',
            'table_names' => ['channels' => 'custom_chat_channels'],
        ]));
        self::assertInstanceOf(VendorMigrationResolver::class, $resolver);
        self::assertTrue($resolver->supports('StepMigration'));
        self::assertFalse($resolver->supports('PackmanMigration'));
        self::assertFalse($resolver->supports('ExternalMigration'));

        self::assertSame('custom_chat_channels', $resolver->resolveTableName('channels', true));
        self::assertSame('chatom_messages', $resolver->resolveTableName('messages', true));
        self::assertSame('chatom_spaces', $resolver->resolveTableName('chatom_spaces', true));
    }

    private function context(): ExecutionContext
    {
        return new ExecutionContext(
            installationId: self::INSTALL_ID,
            tenantId: self::TENANT_ID,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension(self::TENANT_ID, 'site', self::SITE_ID),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );
    }
}

final class StubChatGateway implements ChatGateway
{
    public function space(SpaceId $space): SpaceView
    {
        return new SpaceView($space, [], ['support']);
    }

    public function openChannel(
        SpaceId $space,
        string $name,
        string $title,
        ActorRef $createdBy,
        string $type = 'support',
        array $members = [],
        array $extraData = [],
    ): ChannelView {
        $now = new DateTimeImmutable;

        return new ChannelView(
            id: ChannelId::from('chan-1'),
            space: $space,
            type: $type,
            name: $name,
            title: $title,
            frozen: false,
            revision: 1,
            memberCount: count($members),
            settings: [],
            extraData: $extraData,
            lastMessageAt: null,
            archivedAt: null,
            lockedAt: null,
            createdAt: $now,
            updatedAt: $now,
        );
    }

    public function channel(SpaceId $space, ChannelId $channel): ChannelView
    {
        throw new \LogicException('unused');
    }

    public function listChannels(SpaceId $space, ActorRef $viewer, ?string $type = null, ?string $cursor = null, int $limit = 50): Page
    {
        return new Page([], null);
    }

    public function sendText(SpaceId $space, ChannelId $channel, ActorRef $sender, string $body, ?string $clientMessageId = null, ?MessageId $replyTo = null): SendMessageResult
    {
        $now = new DateTimeImmutable;
        $msg = new MessageView(
            id: MessageId::from('msg-1'),
            channel: $channel,
            sender: $sender,
            type: MessageType::Regular,
            status: MessageStatus::Sent,
            content: MessageDocument::fromPlainText($body),
            body: $body,
            silent: false,
            replyTo: $replyTo,
            parent: null,
            reactions: [],
            clientMessageId: $clientMessageId,
            position: 1,
            revision: 1,
            extraData: null,
            nodes: [],
            contributions: [],
            extra: [],
            editedAt: null,
            createdAt: $now,
            updatedAt: $now,
        );

        return new SendMessageResult($msg, ReceiptCode::Created);
    }

    public function history(SpaceId $space, ChannelId $channel, ?string $cursor = null, int $limit = 50): Page
    {
        return new Page([], null);
    }
}
