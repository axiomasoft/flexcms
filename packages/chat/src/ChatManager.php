<?php

declare(strict_types=1);

namespace FlexCMS\Chat;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelView;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\SendMessageResult;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\SpaceView;
use Chatom\Support\Data\Page;
use DomainException;
use FlexCMS\Access\Contracts\AccessChecker;
use FlexCMS\Chat\Contracts\ChatGateway;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

/**
 * Single consolidated facade for site-scoped chat (Audit fix #3: merges the
 * former space manager and channel service; Audit fix #2: enforces separate
 * `chat.read` and `chat.write` permissions when a Principal is supplied).
 */
final readonly class ChatManager
{
    public const string DEFAULT_CHANNEL_TYPE = 'support';

    public const string DEFAULT_ACTOR_TYPE = 'system';

    public const string DEFAULT_ACTOR_ID = 'site-chat';

    private const string SUBJECT_TYPE_PATTERN = '/^[a-z][a-z0-9_.-]{0,63}$/';

    public function __construct(
        private ChatGateway $gateway,
        private SiteSpaceRepository $spaces,
        private ?AccessChecker $accessChecker = null,
    ) {}

    public function ensureSiteSpace(ExecutionContext $context): SpaceId
    {
        return SpaceId::from($this->spaces->ensureSpace($context));
    }

    public function resolveSpace(SiteChatContext $ctx): SpaceView
    {
        $expectedSpaceId = $ctx->toSpaceId();
        $space = $this->gateway->space($expectedSpaceId);

        if (! $space->id->equals($expectedSpaceId)) {
            throw new DomainException('chat_space_boundary_mismatch');
        }

        return $space;
    }

    /**
     * @param  list<ActorRef>  $members
     * @param  array<string, scalar|null>  $metadata
     */
    public function openThread(
        ExecutionContext $context,
        string $subjectType,
        string $subjectId,
        string $title,
        ?ActorRef $createdBy = null,
        array $members = [],
        array $metadata = [],
        ?Principal $principal = null,
    ): ChannelView {
        if ($principal instanceof Principal) {
            $this->assertPermission($principal, 'chat.write');
        }
        self::assertSubjectAndTitle($subjectType, $subjectId, $title);

        $ctx = SiteChatContext::fromExecutionContext($context);
        $spaceId = $this->ensureSiteSpace($context);
        $actor = $createdBy ?? ActorRef::of(self::DEFAULT_ACTOR_TYPE, self::DEFAULT_ACTOR_ID);

        $channel = $this->gateway->openChannel(
            space: $spaceId,
            name: self::threadName($ctx, $subjectType, $subjectId),
            title: $title,
            createdBy: $actor,
            type: self::DEFAULT_CHANNEL_TYPE,
            members: $members,
            extraData: [
                'site_key' => $ctx->spaceKey(),
                'installation_id' => $ctx->installationId,
                'account_id' => $ctx->accountId,
                'site_id' => $ctx->siteId,
                'locale' => $ctx->locale,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
            ] + $metadata,
        );

        if (! $channel->space->equals($spaceId)) {
            throw new DomainException('chat_channel_space_mismatch');
        }

        return $channel;
    }

    /**
     * @param  list<ActorRef>  $members
     */
    public function openSupportThread(
        SiteChatContext $ctx,
        string $subjectType,
        string $subjectId,
        string $title,
        ?ActorRef $createdBy = null,
        array $members = [],
    ): ChatThreadRef {
        self::assertSubjectAndTitle($subjectType, $subjectId, $title);

        $space = $this->resolveSpace($ctx);
        $siteKey = $ctx->spaceKey();
        $actor = $createdBy ?? ActorRef::of(self::DEFAULT_ACTOR_TYPE, self::DEFAULT_ACTOR_ID);

        $channel = $this->gateway->openChannel(
            space: $space->id,
            name: self::threadName($ctx, $subjectType, $subjectId),
            title: $title,
            createdBy: $actor,
            type: self::DEFAULT_CHANNEL_TYPE,
            members: $members,
            extraData: [
                'site_key' => $siteKey,
                'installation_id' => $ctx->installationId,
                'account_id' => $ctx->accountId,
                'site_id' => $ctx->siteId,
                'locale' => $ctx->locale,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
            ],
        );

        if (! $channel->space->equals($space->id)) {
            throw new DomainException('chat_channel_space_mismatch');
        }

        return new ChatThreadRef(
            spaceId: $channel->space->value,
            channelId: $channel->id->value,
            subjectType: $subjectType,
            subjectId: $subjectId,
            siteKey: $siteKey,
        );
    }

    public function findThread(SiteChatContext $ctx, ChatThreadRef $ref): ChannelView
    {
        $expectedKey = $ctx->spaceKey();
        if ($ref->siteKey !== $expectedKey || $ref->spaceId !== $expectedKey) {
            throw new DomainException('cross_site_chat_thread');
        }

        $expectedSpaceId = $ctx->toSpaceId();
        $channel = $this->gateway->channel($expectedSpaceId, ChannelId::from($ref->channelId));

        if (! $channel->space->equals($expectedSpaceId)) {
            throw new DomainException('chat_channel_space_mismatch');
        }

        return $channel;
    }

    /** @return Page<ChannelView> */
    public function listThreads(
        ExecutionContext $context,
        ActorRef $viewer,
        ?string $cursor = null,
        int $limit = 50,
        ?Principal $principal = null,
    ): Page {
        if ($principal instanceof Principal) {
            $this->assertPermission($principal, 'chat.read');
        }

        return $this->gateway->listChannels(
            space: $this->ensureSiteSpace($context),
            viewer: $viewer,
            type: self::DEFAULT_CHANNEL_TYPE,
            cursor: $cursor,
            limit: $limit,
        );
    }

    public function sendMessage(
        ExecutionContext $context,
        string $channelId,
        ActorRef $sender,
        string $body,
        ?string $clientMessageId = null,
        ?string $replyToMessageId = null,
        ?Principal $principal = null,
    ): SendMessageResult {
        if ($principal instanceof Principal) {
            $this->assertPermission($principal, 'chat.write');
        }

        return $this->gateway->sendText(
            space: $this->ensureSiteSpace($context),
            channel: ChannelId::from($channelId),
            sender: $sender,
            body: $body,
            clientMessageId: $clientMessageId,
            replyTo: $replyToMessageId !== null ? MessageId::from($replyToMessageId) : null,
        );
    }

    /** @return Page<MessageView> */
    public function history(
        ExecutionContext $context,
        string $channelId,
        ?string $cursor = null,
        int $limit = 50,
        ?Principal $principal = null,
    ): Page {
        if ($principal instanceof Principal) {
            $this->assertPermission($principal, 'chat.read');
        }

        return $this->gateway->history(
            space: $this->ensureSiteSpace($context),
            channel: ChannelId::from($channelId),
            cursor: $cursor,
            limit: $limit,
        );
    }

    public static function threadName(SiteChatContext $ctx, string $subjectType, string $subjectId): string
    {
        $canonical = sprintf(
            '%s|%d:%s|%d:%s',
            $ctx->spaceKey(),
            strlen($subjectType),
            $subjectType,
            strlen($subjectId),
            $subjectId,
        );

        return 'thr-'.substr(hash('sha256', $canonical), 0, 32);
    }

    public function assertPermission(Principal $principal, string $permission): void
    {
        if (! $this->accessChecker instanceof AccessChecker) {
            throw new AuthorizationException('forbidden', 403);
        }
        if (! $this->accessChecker->allowed($principal, ChatModule::SPACE_ENTITY, $permission)) {
            throw new AuthorizationException('forbidden', 403);
        }
    }

    private static function assertSubjectAndTitle(string $subjectType, string $subjectId, string $title): void
    {
        if (preg_match(self::SUBJECT_TYPE_PATTERN, $subjectType) !== 1) {
            throw new InvalidArgumentException('invalid_chat_subject_type');
        }

        if ($subjectId === '' || trim($subjectId) !== $subjectId || strlen($subjectId) > 128) {
            throw new InvalidArgumentException('invalid_chat_subject_id');
        }

        if ($title === '' || trim($title) !== $title || strlen($title) > 200) {
            throw new InvalidArgumentException('invalid_chat_thread_title');
        }
    }
}
