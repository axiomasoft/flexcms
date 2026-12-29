<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Http\Concerns;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Http\Request;
use Packman\Attributes\Internal;

/**
 * Pins every forum controller to the forum's OWN chatom space (config('chatom-forum.space'),
 * default 'forum'). It overrides the base Controller::space(), which otherwise reads
 * the space selector off the request and falls back to null (= the DEFAULT space) —
 * so without this the forum would create and read its channels/posts in the default
 * chatom_* tables instead of the isolated forum_* schema.
 *
 * The space is NOT taken from the request here: the forum is a closed domain bound to
 * its space by config (the SINGLE source the provider, the per-space models and the
 * side-table migrations all read), so a client cannot pass ?space=… to escape the
 * isolation. A host app may RENAME the forum's space by overriding config('chatom-forum.space')
 * to any dedicated name before the registry builds; it must NOT be 'default' — the forum
 * requires its own space, and sharing the default messenger space is unsupported in v1
 * (ForumSpaceProvider throws ForumSpaceMisconfiguredException fail-fast).
 */
#[Internal]
trait ResolvesForumSpace
{
    /**
     * The forum space name from config — never the request-carried selector.
     */
    protected function space(Request $request): string
    {
        return resolve(ForumSettings::class)->space;
    }

    protected function forumChannel(Request $request, string $id, ?ChatomException $missing = null): ChannelSnapshot
    {
        $space = SpaceId::from($this->space($request));
        $channel = resolve(ChannelSnapshotReader::class)->find($space, ChannelId::from($id));
        $viewer = resolve(ActorDirectory::class)->refOf($this->actor($request));

        if ($channel === null || ! resolve(ChannelAccess::class)->view($space, $channel->id, $viewer)) {
            throw $missing ?? ChannelNotFoundException::forMessage("Unknown chatom channel [{$id}].");
        }

        return $channel;
    }

    protected function forumMessage(Request $request, string $id, bool $moderation = false): MessageSnapshot
    {
        $space = SpaceId::from($this->space($request));
        $message = resolve(MessageSnapshotReader::class)->find($space, MessageId::from($id));
        $missing = MessageNotFoundException::forMessage("Unknown chatom message [{$id}].");

        if ($message === null) {
            throw $missing;
        }
        $viewer = resolve(ActorDirectory::class)->refOf($this->actor($request));
        $visible = resolve(ViewerMessageReader::class)->visibilityOf($space, $viewer, [new MessageReferenceId($message->channel, $message->id)]);

        if (($visible[$id] ?? null) !== MessageReadVisibility::Visible || (! $moderation && $message->status->isHiddenFromStream())) {
            throw $missing;
        }

        return $message;
    }
}
