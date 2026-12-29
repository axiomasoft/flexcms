<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Authorization\Enums\ChannelAccessIntent;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Channels\Exceptions\ChannelArchivedException;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Members\Data\MemberView;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use DateTimeImmutable;
use Packman\Attributes\Internal;

/** Forum validates its own identities; core decides access on its own current rows. */
#[Internal]
final readonly class ForumActorGuard
{
    public function __construct(
        private ActorDirectory $actors,
        private SpaceDefinitions $spaces,
        private ForumCompanionContext $forum,
        private MessageSnapshotReader $messages,
        private ChannelAccess $access,
        private Authorizer $authorization,
    ) {}

    public function assertOperation(OperationContext $context, Actor $principal): void
    {
        $this->assertAllowed($this->storageSpace($context->space()->value) === $this->storageSpace($this->forum->space()->getId()));
        $this->assertAllowed($this->actors->refOf($principal)->equals($context->actor()));
    }

    public function assertAllowed(bool $allowed): void
    {
        if (! $allowed) {
            throw ActionNotAllowedException::forMessage('This action is unauthorized.');
        }
    }

    public function assertInSpace(OperationContext $context, ChannelSnapshot|ForumTopic|ForumFlag ...$rows): void
    {
        foreach ($rows as $row) {
            $id = $row instanceof ChannelSnapshot ? $row->space->value : $row->chatomSpaceId();
            $this->assertAllowed($this->storageSpace($id) === $this->storageSpace($context->space()->value));
        }
    }

    public function assertInChannel(OperationContext $context, ForumTopic|MessageSnapshot $row, string $column, ChannelSnapshot $channel): void
    {
        $this->assertInSpace($context, $channel);

        if ($row instanceof ForumTopic) {
            $this->assertInSpace($context, $row);
            $id = StoredValue::string(ForumTopic::query()->whereKey($row->getKey())->value($column));
        } else {
            $id = $row->channel->value;
        }
        $this->assertAllowed($id === $channel->id->value);
    }

    public function flaggedPostIn(OperationContext $context, ForumFlag $flag, ChannelSnapshot $channel): MessageSnapshot
    {
        $this->assertInSpace($context, $flag, $channel);
        $id = ForumFlag::query()->whereKey($flag->getKey())->value('message_id');
        $post = $this->messages->find($context->space(), MessageId::from(StoredValue::string($id)));
        $this->assertAllowed($post instanceof MessageSnapshot);
        assert($post instanceof MessageSnapshot);
        $this->assertInChannel($context, $post, 'channel_id', $channel);

        return $post;
    }

    public function locked(OperationContext $context): bool
    {
        return $context->phase() === Phase::Reauthorize;
    }

    public function assertOpen(ChannelSnapshot $channel, bool $write): void
    {
        if ($write && $channel->archivedAt instanceof DateTimeImmutable) {
            throw ChannelArchivedException::forMessage("Chatom channel [{$channel->id->value}] is archived.", ['channel_id' => $channel->id->value]);
        }
    }

    public function allows(ChannelSnapshot $channel, Actor $actor, ?GrantableAction $action, bool $write, ?OperationContext $context = null): bool
    {
        if ($context instanceof OperationContext && $this->locked($context)) {
            $locked = $context->get(LockedChannel::class);
            $this->assertAllowed($locked->snapshot->id->value === $channel->id->value);
            $context->put($this->access->reauthorize($context, $locked, $action,
                $write ? ChannelAccessIntent::Write : ChannelAccessIntent::Read));

            return true;
        }
        $this->assertOpen($channel, $write);
        $ref = $this->actors->refOf($actor);

        return $action instanceof GrantableAction
            ? $this->access->decide($channel->space, $channel->id, $ref, $action)->allowed
            : $this->access->view($channel->space, $channel->id, $ref) && $this->authorization->memberOf($channel->id, $ref, $channel->space) instanceof MemberView;
    }

    private function storageSpace(string $id): string
    {
        $space = SpaceId::from($id);

        return $this->spaces->has($space) ? ($this->spaces->get($space)->aliasOfId() ?? $id) : $id;
    }
}
