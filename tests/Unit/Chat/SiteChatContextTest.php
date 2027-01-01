<?php

declare(strict_types=1);

namespace Tests\Unit\Chat;

use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ArchiveChannel;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelView;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Data\DeleteChannel;
use Chatom\Channels\Data\FindChannel;
use Chatom\Channels\Data\OpenDirectChannel;
use Chatom\Channels\Data\QueryChannels;
use Chatom\Channels\Data\UnarchiveChannel;
use Chatom\Channels\Data\UpdateChannel;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\FindMessages;
use Chatom\Messages\Data\MessageHistory;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\PurgeMessage;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Data\SendMessageResult;
use Chatom\Spaces\Contracts\Spaces;
use Chatom\Spaces\Data\FindSpace;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\SpaceView;
use Chatom\Support\Data\Page;
use DateTimeImmutable;
use DomainException;
use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Principal;
use Flex\Chat\Blocks\ChatWidget\Definition as ChatWidgetDefinition;
use Flex\Chat\ChatManager;
use Flex\Chat\ChatThreadRef;
use Flex\Chat\Internal\ChatomGateway;
use Flex\Chat\SiteChatContext;
use Flex\Chat\SiteSpaceRepository;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ExecutionContextRunner;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Render\Internal\TemplateGuard;
use Illuminate\Database\ConnectionResolverInterface;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;

final class SiteChatContextTest extends TestCase
{
    private function spaces(): SiteSpaceRepository
    {
        return new SiteSpaceRepository(new ExecutionContextRunner(new ContextStateHolder), self::createStub(ConnectionResolverInterface::class));
    }

    public function test_space_key_is_deterministic_and_chatom_compatible(): void
    {
        $a = new SiteChatContext('inst-1', 'acc-1', 'site-1', 'en');
        $b = new SiteChatContext('inst-1', 'acc-1', 'site-1', 'en');

        self::assertSame($a->spaceKey(), $b->spaceKey());
        self::assertLessThanOrEqual(64, strlen($a->spaceKey()));
        self::assertSame($a->spaceKey(), $a->toSpaceId()->value);
        self::assertSame($a->spaceKey(), $a->toTenantKey()->value);

        self::assertNotSame($a->spaceKey(), (new SiteChatContext('inst-2', 'acc-1', 'site-1', 'en'))->spaceKey());
        self::assertNotSame($a->spaceKey(), (new SiteChatContext('inst-1', 'acc-2', 'site-1', 'en'))->spaceKey());
        self::assertNotSame($a->spaceKey(), (new SiteChatContext('inst-1', 'acc-1', 'site-2', 'en'))->spaceKey());
        self::assertNotSame($a->spaceKey(), (new SiteChatContext('inst-1', 'acc-1', 'site-1', 'de'))->spaceKey());
    }

    public function test_from_execution_context_matches_segments(): void
    {
        $ctx = new ExecutionContext(
            installationId: 'inst-1',
            tenantId: 'acc-1',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('acc-1', 'site', 'site-1'),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );
        $chat = SiteChatContext::fromExecutionContext($ctx);

        self::assertSame('inst-1', $chat->installationId);
        self::assertSame('acc-1', $chat->accountId);
        self::assertSame('site-1', $chat->siteId);
        self::assertSame('ru', $chat->locale);
    }

    public function test_space_key_avoids_delimiter_ambiguity(): void
    {
        $first = new SiteChatContext('ab', 'c', 'site-1', 'en');
        $second = new SiteChatContext('a', 'bc', 'site-1', 'en');

        self::assertNotSame($first->spaceKey(), $second->spaceKey());
    }

    public function test_equals_requires_all_scope_segments(): void
    {
        $base = new SiteChatContext('inst-1', 'acc-1', 'site-1', 'en');

        self::assertTrue($base->equals(new SiteChatContext('inst-1', 'acc-1', 'site-1', 'en')));
        self::assertFalse($base->equals(new SiteChatContext('inst-2', 'acc-1', 'site-1', 'en')));
        self::assertFalse($base->equals(new SiteChatContext('inst-1', 'acc-2', 'site-1', 'en')));
        self::assertFalse($base->equals(new SiteChatContext('inst-1', 'acc-1', 'site-2', 'en')));
        self::assertFalse($base->equals(new SiteChatContext('inst-1', 'acc-1', 'site-1', 'ru')));
    }

    public function test_assert_same_site_allows_locale_switch_and_rejects_cross_tenant(): void
    {
        $en = new SiteChatContext('inst-1', 'acc-1', 'site-1', 'en');
        $ru = new SiteChatContext('inst-1', 'acc-1', 'site-1', 'ru');

        $en->assertSameSite($ru);
        $this->addToAssertionCount(1);

        foreach ([
            [new SiteChatContext('inst-2', 'acc-1', 'site-1', 'en'), 'cross_installation_chat_context'],
            [new SiteChatContext('inst-1', 'acc-2', 'site-1', 'en'), 'cross_account_chat_context'],
            [new SiteChatContext('inst-1', 'acc-1', 'site-2', 'en'), 'cross_site_chat_context'],
        ] as [$other, $expectedMessage]) {
            try {
                $en->assertSameSite($other);
                self::fail("Expected DomainException({$expectedMessage})");
            } catch (DomainException $e) {
                self::assertSame($expectedMessage, $e->getMessage());
            }
        }
    }

    public function test_rejects_invalid_context_segments(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SiteChatContext(' inst-1 ', 'acc-1', 'site-1', 'en');
    }

    public function test_chat_thread_ref_round_trip_and_equality(): void
    {
        $ref = new ChatThreadRef('cht-space-1', 'chan-1', 'order', 'ord-42', 'cht-space-1');
        $same = new ChatThreadRef('cht-space-1', 'chan-1', 'order', 'ord-42', 'cht-space-1');
        $diff = new ChatThreadRef('cht-space-1', 'chan-2', 'order', 'ord-42', 'cht-space-1');

        self::assertTrue($ref->equals($same));
        self::assertFalse($ref->equals($diff));
        self::assertSame([
            'spaceId' => 'cht-space-1',
            'channelId' => 'chan-1',
            'subjectType' => 'order',
            'subjectId' => 'ord-42',
            'siteKey' => 'cht-space-1',
        ], $ref->toArray());

        $this->expectException(InvalidArgumentException::class);
        new ChatThreadRef('', 'chan-1', 'order', 'ord-42', 'cht-space-1');
    }

    public function test_merged_chat_manager_wraps_chatom_gateway_and_enforces_space_boundary(): void
    {
        $siteA = new SiteChatContext('inst-1', 'acc-1', 'site-a', 'en');
        $siteB = new SiteChatContext('inst-1', 'acc-1', 'site-b', 'en');
        $spaces = new InMemorySpaces;
        $channels = new InMemoryChannels;
        $messages = new InMemoryMessages;
        $allowAll = new class implements AccessChecker
        {
            public function allowed(\Flex\Foundation\Context\Contracts\Principal $p, string $entityKey, string $action): bool
            {
                return true;
            }

            public function canOnRecord(\Flex\Foundation\Context\Contracts\Principal $p, string $action, object $record): bool
            {
                return true;
            }
        };
        $actor = Principal::system('chat-test', 'acc-1');
        $manager = new ChatManager(new ChatomGateway($spaces, $channels, $messages), $this->spaces(), $allowAll);

        $thread = $manager->openSupportThread($siteA, $actor, 'order', 'ORD-1001', 'Order #1001 Help');

        self::assertSame($siteA->spaceKey(), $thread->spaceId);
        self::assertSame($siteA->spaceKey(), $thread->siteKey);
        self::assertSame('order', $thread->subjectType);
        self::assertSame('ORD-1001', $thread->subjectId);
        self::assertNotNull($channels->lastCreate);
        self::assertSame('support', $channels->lastCreate->type);
        self::assertSame('order', $channels->lastCreate->extraData['subject_type'] ?? null);
        self::assertSame('ORD-1001', $channels->lastCreate->extraData['subject_id'] ?? null);
        self::assertSame($siteA->siteId, $channels->lastCreate->extraData['site_id'] ?? null);

        $found = $manager->findThread($siteA, $actor, $thread);
        self::assertSame($thread->channelId, $found->id->value);

        try {
            $manager->findThread($siteB, $actor, $thread);
            self::fail('Expected cross_site_chat_thread exception');
        } catch (DomainException $e) {
            self::assertSame('cross_site_chat_thread', $e->getMessage());
        }

        $poisonedSpaces = new readonly class($siteB->toSpaceId()) implements Spaces
        {
            public function __construct(private SpaceId $wrong) {}

            public function find(FindSpace $query): SpaceView
            {
                return new SpaceView($this->wrong, [], ['support']);
            }

            public function default(): SpaceView
            {
                return new SpaceView($this->wrong, [], ['support']);
            }

            public function all(): array
            {
                return [];
            }
        };

        $poisonedManager = new ChatManager(new ChatomGateway($poisonedSpaces, $channels, $messages), $this->spaces(), $allowAll);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('chat_space_boundary_mismatch');
        $poisonedManager->resolveSpace($siteA);
    }

    public function test_open_support_thread_rejects_invalid_subject_type(): void
    {
        $allowAll = new class implements AccessChecker
        {
            public function allowed(\Flex\Foundation\Context\Contracts\Principal $p, string $entityKey, string $action): bool
            {
                return true;
            }

            public function canOnRecord(\Flex\Foundation\Context\Contracts\Principal $p, string $action, object $record): bool
            {
                return true;
            }
        };
        $manager = new ChatManager(
            new ChatomGateway(new InMemorySpaces, new InMemoryChannels, new InMemoryMessages),
            $this->spaces(),
            $allowAll,
        );
        $site = new SiteChatContext('inst-1', 'acc-1', 'site-a', 'en');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_chat_subject_type');
        $manager->openSupportThread($site, Principal::system('chat-test', 'acc-1'), 'Invalid Type!', '123', 'Title');
    }

    public function test_chat_widget_view_passes_template_guard_and_required_slots(): void
    {
        $definition = ChatWidgetDefinition::describe();
        $viewPath = dirname(__DIR__, 3).'/packages/chat/blocks/ChatWidget/'.$definition['variants']['default']['view'];
        $source = (string) file_get_contents($viewPath);

        TemplateGuard::assertSafeTemplate($source, 'blocks/ChatWidget/views/default.blade.php');
        self::assertSame([], TemplateGuard::missingRequiredSlots($source, $definition['publicData']['required'], ['view']));
    }
}

final class InMemorySpaces implements Spaces
{
    public function find(FindSpace $query): SpaceView
    {
        return new SpaceView($query->space, [], ['support', 'messaging', 'team']);
    }

    public function default(): SpaceView
    {
        return new SpaceView(SpaceId::from('default'), [], ['support']);
    }

    public function all(): array
    {
        return [];
    }
}

final class InMemoryChannels implements Channels
{
    public ?CreateChannel $lastCreate = null;

    /** @var array<string, ChannelView> */
    private array $items = [];

    public function create(CreateChannel $command): ChannelView
    {
        $this->lastCreate = $command;
        $now = new DateTimeImmutable;
        $id = ChannelId::from('chan-'.(count($this->items) + 1));
        $space = $command->space ?? SpaceId::from('default');
        $view = new ChannelView(
            id: $id,
            space: $space,
            type: $command->type,
            name: $command->name,
            title: $command->title,
            frozen: false,
            revision: 1,
            memberCount: count($command->members),
            settings: $command->settings,
            extraData: $command->extraData,
            lastMessageAt: null,
            archivedAt: null,
            lockedAt: null,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->items[$id->value] = $view;

        return $view;
    }

    public function openDirect(OpenDirectChannel $command): ChannelView
    {
        throw new DomainException('unused');
    }

    public function find(FindChannel $query): ChannelView
    {
        return $this->items[$query->channel->value];
    }

    public function query(QueryChannels $query): Page
    {
        $matched = array_values(array_filter(
            $this->items,
            static fn (ChannelView $c): bool => (! $query->space instanceof SpaceId || $c->space->equals($query->space))
                && ($query->type === null || $c->type === $query->type),
        ));

        return new Page($matched, null);
    }

    public function update(UpdateChannel $command): ChannelView
    {
        throw new DomainException('unused');
    }

    public function archive(ArchiveChannel $command): ChannelView
    {
        throw new DomainException('unused');
    }

    public function unarchive(UnarchiveChannel $command): ChannelView
    {
        throw new DomainException('unused');
    }

    public function delete(DeleteChannel $command): void
    {
        throw new DomainException('unused');
    }
}

final class InMemoryMessages implements Messages
{
    public function send(SendMessage $command): SendMessageResult
    {
        throw new DomainException('unused');
    }

    public function edit(EditMessage $command): MessageView
    {
        throw new DomainException('unused');
    }

    public function delete(DeleteMessage $command): void
    {
        throw new DomainException('unused');
    }

    public function purge(PurgeMessage $command): void
    {
        throw new DomainException('unused');
    }

    public function find(FindMessage $query): MessageView
    {
        throw new DomainException('unused');
    }

    /** @return list<MessageView> */
    public function findMany(FindMessages $query): array
    {
        return [];
    }

    public function history(MessageHistory $query): Page
    {
        return new Page([], null);
    }
}
