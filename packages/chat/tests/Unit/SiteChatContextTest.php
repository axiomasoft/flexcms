<?php

declare(strict_types=1);

namespace FlexCMS\Chat\Tests\Unit;

use Chatom\Actors\Data\ActorRef;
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
use Chatom\Spaces\Contracts\Spaces;
use Chatom\Spaces\Data\FindSpace;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\SpaceView;
use Chatom\Support\Data\Page;
use DateTimeImmutable;
use DomainException;
use FlexCMS\Chat\Blocks\ChatWidget\Definition as ChatWidgetDefinition;
use FlexCMS\Chat\ChatThreadRef;
use FlexCMS\Chat\SiteChatChannelService;
use FlexCMS\Chat\SiteChatContext;
use FlexCMS\Render\Internal\TemplateGuard;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SiteChatContextTest extends TestCase
{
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

    public function test_open_support_thread_wraps_chatom_contracts_and_enforces_space_boundary(): void
    {
        $siteA = new SiteChatContext('inst-1', 'acc-1', 'site-a', 'en');
        $siteB = new SiteChatContext('inst-1', 'acc-1', 'site-b', 'en');
        $spaces = new InMemorySpaces();
        $channels = new InMemoryChannels();
        $service = new SiteChatChannelService($spaces, $channels);

        $thread = $service->openSupportThread($siteA, 'order', 'ORD-1001', 'Order #1001 Help');

        self::assertSame($siteA->spaceKey(), $thread->spaceId);
        self::assertSame($siteA->spaceKey(), $thread->siteKey);
        self::assertSame('order', $thread->subjectType);
        self::assertSame('ORD-1001', $thread->subjectId);
        self::assertNotNull($channels->lastCreate);
        self::assertSame('support', $channels->lastCreate->type);
        self::assertSame('order', $channels->lastCreate->extraData['subject_type'] ?? null);
        self::assertSame('ORD-1001', $channels->lastCreate->extraData['subject_id'] ?? null);
        self::assertSame($siteA->siteId, $channels->lastCreate->extraData['site_id'] ?? null);

        $found = $service->findThread($siteA, $thread);
        self::assertSame($thread->channelId, $found->id->value);

        $page = $service->listSiteThreads($siteA, ActorRef::of('user', 'agent-1'));
        self::assertSame(1, count($page->items));
        self::assertSame($siteA->spaceKey(), $channels->lastQuery?->space?->value);

        try {
            $service->findThread($siteB, $thread);
            self::fail('Expected cross_site_chat_thread exception');
        } catch (DomainException $e) {
            self::assertSame('cross_site_chat_thread', $e->getMessage());
        }

        $poisonedSpaces = new class($siteB->toSpaceId()) implements Spaces
        {
            public function __construct(private readonly SpaceId $wrong) {}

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

        $poisonedService = new SiteChatChannelService($poisonedSpaces, $channels);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('chat_space_boundary_mismatch');
        $poisonedService->resolveSpace($siteA);
    }

    public function test_open_support_thread_rejects_invalid_subject_type(): void
    {
        $service = new SiteChatChannelService(new InMemorySpaces(), new InMemoryChannels());
        $site = new SiteChatContext('inst-1', 'acc-1', 'site-a', 'en');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_chat_subject_type');
        $service->openSupportThread($site, 'Invalid Type!', '123', 'Title');
    }

    public function test_chat_widget_view_passes_template_guard_and_required_slots(): void
    {
        $definition = ChatWidgetDefinition::describe();
        $viewPath = dirname(__DIR__, 2).'/blocks/ChatWidget/'.$definition['variants']['default']['view'];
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
    public ?QueryChannels $lastQuery = null;

    /** @var array<string, ChannelView> */
    private array $items = [];

    public function create(CreateChannel $command): ChannelView
    {
        $this->lastCreate = $command;
        $now = new DateTimeImmutable();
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
        $this->lastQuery = $query;
        $matched = array_values(array_filter(
            $this->items,
            static fn (ChannelView $c): bool => ($query->space === null || $c->space->equals($query->space))
                && ($query->type === null || $c->type === $query->type),
        ));

        return new Page($matched, null, false);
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
