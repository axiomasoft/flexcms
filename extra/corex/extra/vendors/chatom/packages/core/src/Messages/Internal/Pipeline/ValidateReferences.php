<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Persistence\MessageHides;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule as MessageVisibility;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\Pipeline\RunningOperation;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

/**
 * A reply or thread parent must be a message of the same channel that the sender is shown: MessageVisibility for
 * the sender in that channel, so a deleted target is refused for everyone and a pending or hidden one for everyone but
 * a moderator of the channel. A target the sender is not shown answers exactly like a missing id (`reply_to_invalid`,
 * `parent_invalid`): accepting it would tell a member that a withheld message with a guessed id exists, which a
 * sequential id strategy makes enumerable. Replies already stored keep their reply/parent/root ids (structure).
 * Without this check any id was stored verbatim: a sender could anchor a message to a message of a channel they cannot
 * read, and a malformed id reached the uuid column as a driver error. Ancestors above the parent may be deleted or
 * withheld; the root is derived through them.
 *
 * A parent additionally needs threads on both the channel type and the space (`threads_disabled` otherwise, checked
 * before the parent is looked up). The stage derives the thread root from the parent it validated and carries it on
 * the command: root = parent's root, or the parent itself when it is top-level. reply_to is independent of threads.
 */
#[Internal]
final readonly class ValidateReferences implements Stage
{
    public function __construct(
        private MessageRepository $messages,
        private ChannelRepository $channels,
        private ChannelTypeRegistry $types,
        private SpaceDefinitions $spaces,
        private ?ActorDirectory $actors = null,
        private ?MessageHides $hides = null,
    ) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);

        $fingerprint = [$data->replyToId, $data->parentId, $data->threadRootId, $data->channelId, $data->space];
        if ($context instanceof RunningOperation && $context->alreadyValidated(self::class, $fingerprint)) {
            return;
        }

        if ($data->replyToId !== null && ! $this->inChannel($this->target($data->replyToId, $data), $data->channelId, $data)) {
            throw new MessageRejectedException(reason: RejectionCode::ReplyToInvalid);
        }

        $root = $data->parentId === null ? null : $this->threadRoot($context, $data, $data->parentId);

        if ($data->threadRootId !== $root) {
            $context->replaceCommand($data->withThreadRoot($root));
        }

        if ($context instanceof RunningOperation) {
            $context->markValidated(self::class, [$data->replyToId, $data->parentId, $root, $data->channelId, $data->space]);
        }
    }

    private function threadRoot(OperationContext $context, SendMessageInput $data, string $parentId): string
    {
        if (! $this->threadsEnabled($context)) {
            throw new MessageRejectedException(reason: RejectionCode::ThreadsDisabled);
        }

        $parent = $this->target($parentId, $data);

        if (! $parent instanceof Message || ! $this->inChannel($parent, $data->channelId, $data)) {
            throw new MessageRejectedException(reason: RejectionCode::ParentInvalid);
        }

        if ($parent->parent_id === null) {
            return Values::string($parent->getKey());
        }

        // A reply written before thread roots were stored has none yet: derive it from its chain instead.
        $root = $parent->thread_root_id ?? $this->messages->threadRootOf(reply: $parent, space: $data->space);

        return $root === null ? throw new MessageRejectedException(reason: RejectionCode::ParentInvalid) : Values::string($root);
    }

    private function threadsEnabled(OperationContext $context): bool
    {
        $type = $context->channelType();

        return $type !== null
            && $this->types->has($type)
            && $this->types->get($type)->threads
            && $this->spaces->get($context->space())->featureEnabled('threads');
    }

    private function target(string $id, SendMessageInput $data): ?Message
    {
        return $this->messages->findWithTrashed(id: $id, space: $data->space);
    }

    /** A message of the channel that the sender is shown: the stream, or the withheld ones of a channel they moderate. */
    private function inChannel(?Message $target, string $channelId, SendMessageInput $data): bool
    {
        if (! $target instanceof Message || Values::string($target->channel_id) !== $channelId) {
            return false;
        }

        $space = SpaceId::from($data->space ?? 'default');
        $senderRef = ($this->actors ?? resolve(ActorDirectory::class))->refOf($data->sender);

        if (($this->hides ?? resolve(MessageHides::class))->contains($space, Values::string($target->getKey()), $senderRef)) {
            return false;
        }

        if (MessageVisibility::stream()->shows($target)) {
            return true;
        }

        $channel = $target->trashed() ? null : $this->channels->find(id: $channelId, space: $data->space);

        return $channel instanceof Channel && MessageVisibility::forViewer($data->sender, $channel)->shows($target);
    }
}
