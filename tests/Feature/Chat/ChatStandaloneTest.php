<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelView;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\SendMessageResult;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\SpaceView;
use Chatom\Support\Data\Page;
use DateTimeImmutable;
use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Principal as AccessPrincipal;
use Flex\Chat\ChatManager;
use Flex\Chat\ChatModule;
use Flex\Chat\ChatServiceProvider;
use Flex\Chat\Contracts\ChatGateway;
use Flex\Chat\SchemaSets;
use Flex\Chat\SiteSpaceRepository;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ExecutionContextRunner;
use Flex\Foundation\Context\ScopeDimension;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;
use Tests\Support\TestEnvironment;

/**
 * Verifies `packages/chat` (`flexcms/chat`) operates standalone without `flexcms/site`.
 */
final class ChatStandaloneTest extends TestCase
{
    private const string INSTALL_ID = '01950000-0000-7000-8000-000000000001';

    private const string TENANT_ID = '01950000-0000-7000-8000-000000000010';

    private const string SCOPE_ID = '01950000-0000-7000-8000-000000000200';

    private string $schemaName = '';

    private ?Container $previousContainer = null;

    private ?ConnectionInterface $connection = null;

    private ConnectionResolverInterface $connections;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->schemaName = 'p09_chat_standalone_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $app->singleton('config', static fn (): Repository => new Repository([
            'flexcms-chat' => [
                'register_chatom_providers' => false,
                'modules' => [],
            ],
        ]));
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

    public function test_composer_suggests_site_instead_of_requiring_it_and_prerequisites_are_conditional(): void
    {
        $composerPath = dirname(__DIR__, 3).'/packages/chat/composer.json';
        /** @var array{name: string, require: array<string, string>, suggest?: array<string, string>, extra: array{flexcms: array{layer: string}}} $composer */
        $composer = json_decode((string) file_get_contents($composerPath), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('flexcms/chat', $composer['name']);
        self::assertSame('cms', $composer['extra']['flexcms']['layer']);
        self::assertArrayNotHasKey('flexcms/site', $composer['require']);
        self::assertArrayHasKey('flexcms/site', $composer['suggest'] ?? []);
        self::assertSame('flexcms/chat', ChatModule::NAME);

        self::assertSame([], (new SchemaSets(siteInstalled: false))->sets()[0]->prerequisiteSets);
        self::assertSame(['flexcms/site:tenant'], (new SchemaSets(siteInstalled: true))->sets()[0]->prerequisiteSets);
    }

    public function test_chat_migrates_boots_and_binds_spaces_without_site_tables(): void
    {
        $app = Container::getInstance();
        self::assertInstanceOf(Application::class, $app);

        $provider = new ChatServiceProvider($app);
        $provider->register();

        /** @var object $migration */
        $migration = require dirname(__DIR__, 3).'/packages/chat/database/migrations/2026_12_26_000100_create_cht_site_spaces.php';
        self::assertTrue(method_exists($migration, 'up'));
        $migration->up();

        // Confirm zero site_* tables exist in this standalone schema.
        $siteTables = DB::select(
            "SELECT tablename FROM pg_tables WHERE schemaname = ? AND tablename LIKE 'site_%'",
            [$this->schemaName],
        );
        self::assertSame([], $siteTables);

        $runner = new ExecutionContextRunner(new ContextStateHolder);
        $repo = new SiteSpaceRepository($runner, $this->connections);
        $gateway = new class implements ChatGateway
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
                    id: ChannelId::from('standalone-chan-1'),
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
                throw new \LogicException('unused');
            }

            public function history(SpaceId $space, ChannelId $channel, ?string $cursor = null, int $limit = 50): Page
            {
                return new Page([], null);
            }
        };

        $ctx = new ExecutionContext(
            installationId: self::INSTALL_ID,
            tenantId: self::TENANT_ID,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension(self::TENANT_ID, 'workspace', self::SCOPE_ID),
            locale: 'en',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );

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
        $manager = new ChatManager($gateway, $repo, $allowAll);
        $channel = $manager->openThread($ctx, AccessPrincipal::system('chat-standalone', self::TENANT_ID), 'ticket', 't-42', 'Standalone chat');
        self::assertSame('standalone-chan-1', $channel->id->value);
        self::assertSame(1, DB::table('cht_site_spaces')->count());
    }
}
