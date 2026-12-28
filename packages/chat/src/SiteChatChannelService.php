<?php

declare(strict_types=1);

namespace FlexCMS\Chat;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelView;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Data\FindChannel;
use Chatom\Channels\Data\QueryChannels;
use Chatom\Spaces\Contracts\Spaces;
use Chatom\Spaces\Data\FindSpace;
use Chatom\Spaces\Data\SpaceView;
use Chatom\Support\Data\Page;
use DomainException;
use InvalidArgumentException;

final readonly class SiteChatChannelService
{
    public const string DEFAULT_CHANNEL_TYPE = 'support';

    public const string DEFAULT_ACTOR_TYPE = 'system';

    public const string DEFAULT_ACTOR_ID = 'site-chat';

    private const string SUBJECT_TYPE_PATTERN = '/^[a-z][a-z0-9_.-]{0,63}$/';

    public function __construct(
        private Spaces $spaces,
        private Channels $channels,
    ) {}

    public function resolveSpace(SiteChatContext $ctx): SpaceView
    {
        $expectedSpaceId = $ctx->toSpaceId();
        $space = $this->spaces->find(new FindSpace($expectedSpaceId));

        if (! $space->id->equals($expectedSpaceId)) {
            throw new DomainException('chat_space_boundary_mismatch');
        }

        return $space;
    }

    /**
     * Opens a site-scoped support thread linked to an arbitrary domain subject
     * (for example "support_ticket", "page", or "order") via generic strings.
     *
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
        if (preg_match(self::SUBJECT_TYPE_PATTERN, $subjectType) !== 1) {
            throw new InvalidArgumentException('invalid_chat_subject_type');
        }

        if ($subjectId === '' || trim($subjectId) !== $subjectId || strlen($subjectId) > 128) {
            throw new InvalidArgumentException('invalid_chat_subject_id');
        }

        if ($title === '' || trim($title) !== $title || strlen($title) > 200) {
            throw new InvalidArgumentException('invalid_chat_thread_title');
        }

        $space = $this->resolveSpace($ctx);
        $siteKey = $ctx->spaceKey();
        $actor = $createdBy ?? ActorRef::of(self::DEFAULT_ACTOR_TYPE, self::DEFAULT_ACTOR_ID);

        $channel = $this->channels->create(new CreateChannel(
            type: self::DEFAULT_CHANNEL_TYPE,
            createdBy: $actor,
            space: $space->id,
            name: self::threadName($ctx, $subjectType, $subjectId),
            title: $title,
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
        ));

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
        $channel = $this->channels->find(new FindChannel(ChannelId::from($ref->channelId), $expectedSpaceId));

        if (! $channel->space->equals($expectedSpaceId)) {
            throw new DomainException('chat_channel_space_mismatch');
        }

        return $channel;
    }

    /** @return Page<ChannelView> */
    public function listSiteThreads(SiteChatContext $ctx, ActorRef $viewer, ?string $cursor = null, int $limit = 50): Page
    {
        return $this->channels->query(new QueryChannels(
            viewer: $viewer,
            space: $ctx->toSpaceId(),
            type: self::DEFAULT_CHANNEL_TYPE,
            cursor: $cursor,
            limit: $limit,
        ));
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
}
