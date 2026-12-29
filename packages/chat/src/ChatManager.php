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
use Chatom\Support\Data\Page;
use CoreX\Chat\Contracts\ChatGateway;
use FlexCMS\Sites\SiteScope;

/**
 * Clean, typed facade for site-scoped chat powered by CoreX\Chat\Contracts\ChatGateway
 * and `cht_site_spaces`.
 */
final readonly class ChatManager
{
    public function __construct(
        private ChatGateway $gateway,
        private SiteSpaceRepository $spaces,
    ) {}

    public function ensureSiteSpace(SiteScope $scope): SpaceId
    {
        return SpaceId::from($this->spaces->ensureSpace($scope));
    }

    /**
     * @param  list<ActorRef>  $members
     * @param  array<string, scalar|null>  $metadata
     */
    public function openThread(
        SiteScope $scope,
        string $subjectType,
        string $subjectId,
        string $title,
        ?ActorRef $createdBy = null,
        array $members = [],
        array $metadata = [],
    ): ChannelView {
        $ctx = SiteChatContext::fromSiteScope($scope);
        $spaceId = $this->ensureSiteSpace($scope);
        $actor = $createdBy ?? ActorRef::of(SiteChatChannelService::DEFAULT_ACTOR_TYPE, SiteChatChannelService::DEFAULT_ACTOR_ID);

        return $this->gateway->openChannel(
            space: $spaceId,
            name: SiteChatChannelService::threadName($ctx, $subjectType, $subjectId),
            title: $title,
            createdBy: $actor,
            type: SiteChatChannelService::DEFAULT_CHANNEL_TYPE,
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
    }

    /** @return Page<ChannelView> */
    public function listThreads(
        SiteScope $scope,
        ActorRef $viewer,
        ?string $cursor = null,
        int $limit = 50,
    ): Page {
        return $this->gateway->listChannels(
            space: $this->ensureSiteSpace($scope),
            viewer: $viewer,
            type: SiteChatChannelService::DEFAULT_CHANNEL_TYPE,
            cursor: $cursor,
            limit: $limit,
        );
    }

    public function sendMessage(
        SiteScope $scope,
        string $channelId,
        ActorRef $sender,
        string $body,
        ?string $clientMessageId = null,
        ?string $replyToMessageId = null,
    ): SendMessageResult {
        return $this->gateway->sendText(
            space: $this->ensureSiteSpace($scope),
            channel: ChannelId::from($channelId),
            sender: $sender,
            body: $body,
            clientMessageId: $clientMessageId,
            replyTo: $replyToMessageId !== null ? MessageId::from($replyToMessageId) : null,
        );
    }

    /** @return Page<MessageView> */
    public function history(
        SiteScope $scope,
        string $channelId,
        ?string $cursor = null,
        int $limit = 50,
    ): Page {
        return $this->gateway->history(
            space: $this->ensureSiteSpace($scope),
            channel: ChannelId::from($channelId),
            cursor: $cursor,
            limit: $limit,
        );
    }
}
