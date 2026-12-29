<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal;

use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Data\LockedMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReadLockScope;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Reads\ReadStorage;
use Chatom\Messages\Internal\Reads\SnapshotMapper;
use Chatom\Messages\Internal\Reads\TransactionEpochs;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Closure;
use Illuminate\Contracts\Container\Container;
use LogicException;
use Packman\Attributes\Internal;
use WeakMap;

/** The dispatcher owns registry lifetime; public handles hold values only.
 * @phpstan-type HandleEntry array{context: OperationContext, scope: MessageReadLockScope, row: Channel|Message, member: ?ChannelMember, locked?: LockedChannel}
 * @phpstan-type ChannelEntry array{context: OperationContext, scope: MessageReadLockScope, row: Channel, member: ?ChannelMember, locked?: LockedChannel}
 * @phpstan-type MessageEntry array{context: OperationContext, scope: MessageReadLockScope, row: Message, member: ?ChannelMember, locked: LockedChannel}
 */
#[Internal]
final class OperationHandles
{
    /** @var WeakMap<object, HandleEntry> */
    private WeakMap $handles;

    public function __construct(private readonly ReadStorage $storage, private readonly TransactionEpochs $epochs, private readonly Container $container)
    {
        $this->handles = new WeakMap;
    }

    /** @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function dispatch(Closure $work): mixed
    {
        return $this->epochs->dispatch($work);
    }

    /** @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function run(OperationContext $context, Closure $work): mixed
    {
        $connection = $this->storage->transactions->connection($context->space());

        if ($connection->getName() !== $context->connection()) {
            throw new LogicException('Foreign operation connection.');
        }

        try {
            return $this->epochs->operation($context, $connection, $work);
        } finally {
            foreach ($this->handles as $handle => $entry) {
                if ($entry['context'] === $context) {
                    unset($this->handles[$handle]);
                }
            }
        }
    }

    public function assertLive(OperationContext $context): void
    {
        $this->epochs->assertOperation($context, [Phase::Lock, Phase::Reauthorize, Phase::Persist, Phase::Project, Phase::Record]);
    }

    public function lockChannel(OperationContext $context, ChannelId $channel): LockedChannel
    {
        $this->epochs->assertOperation($context, [Phase::Lock]);
        foreach ($this->handles as $handle => $entry) {
            if ($handle instanceof LockedChannel && $entry['context'] === $context) {
                if ($handle->snapshot->id->value === $channel->value) {
                    $this->channel($context, $handle);

                    return $handle;
                }

                if (strcmp($handle->snapshot->id->value, $channel->value) > 0) {
                    throw new LogicException('Channels must be locked in canonical order.');
                }
            }

            if ($handle instanceof LockedMessage && $entry['context'] === $context) {
                throw new LogicException('All channel locks must precede message locks.');
            }
        }
        $row = $this->container->make(ChannelRepository::class)->lockChannelTransition($channel->value, $context->space()->value);
        $this->storage->transactions->assertSame($context->space(), $row);

        if ($row->trashed()) {
            throw ChannelNotFoundException::forMessage('Channel is deleted.');
        }
        $member = $this->container->make(ChannelRepository::class)->lockActiveMember($channel->value, $context->actor(), $context->space()->value);

        if ($member !== null) {
            $this->storage->transactions->assertSame($context->space(), $member);
        }
        $snapshot = SnapshotMapper::channel($context->space(), $row->attributesToArray());
        $handle = (Closure::bind(static fn (): LockedChannel => new LockedChannel($snapshot, $context->operationId(), $context->space()), null, LockedChannel::class))();
        $scope = $this->epochs->issue($this->storage->transactions->connection($context->space()), $context->space(), [$snapshot]);
        $this->handles[$handle] = ['context' => $context, 'scope' => $scope, 'row' => $row, 'member' => $member];

        return $handle;
    }

    /**
     * @return ChannelEntry */
    public function channel(OperationContext $context, LockedChannel $channel): array
    {
        $entry = $this->entry($context, $channel);

        if (! $entry['row'] instanceof Channel) {
            throw new LogicException('Expected a channel handle.');
        }

        return $entry;
    }

    public function lockedChannelModel(OperationContext $context, LockedChannel $channel): Channel
    {
        return $this->channel($context, $channel)['row'];
    }

    public function authorize(OperationContext $context, LockedChannel $locked, AuthorizedChannel $authorized): void
    {
        $this->epochs->assertOperation($context, [Phase::Reauthorize]);
        $entry = $this->channel($context, $locked);
        $scope = $this->epochs->issue($this->storage->transactions->connection($context->space()), $context->space(), [$locked->snapshot]);
        $this->handles[$authorized] = [...$entry, 'scope' => $scope, 'locked' => $locked];
    }

    /**
     * @return ChannelEntry */
    public function authorized(OperationContext $context, AuthorizedChannel $authorized, ?LockedMessage $message = null): array
    {
        $entry = $this->entry($context, $authorized);

        if (! $entry['row'] instanceof Channel) {
            throw new LogicException('Expected a channel handle.');
        }

        if ($message instanceof LockedMessage && ($this->message($context, $message)['locked']) !== ($entry['locked'] ?? throw new LogicException('Authorization has no channel lock.'))) {
            throw new LogicException('Message and authorization belong to different channel locks.');
        }

        return $entry;
    }

    public function lockMessage(OperationContext $context, LockedChannel $channel, MessageId $message): LockedMessage
    {
        $this->epochs->assertOperation($context, [Phase::Lock]);
        $entry = $this->channel($context, $channel);
        $row = $this->container->make(MessageRepository::class)->lockInChannel($channel->snapshot->id->value, $message->value, $context->space()->value);

        if ($row === null || $row->trashed()) {
            throw MessageNotFoundException::forMessage('Message is unavailable.');
        }
        $this->storage->transactions->assertSame($context->space(), $row);
        $snapshot = SnapshotMapper::message($row->attributesToArray());
        $handle = (Closure::bind(static fn (): LockedMessage => new LockedMessage($snapshot), null, LockedMessage::class))();
        // The message may be acquired in a deeper savepoint than its channel.
        $scope = $this->epochs->issue($this->storage->transactions->connection($context->space()), $context->space(), [$channel->snapshot]);
        $this->handles[$handle] = [...$entry, 'scope' => $scope, 'row' => $row, 'locked' => $channel];

        return $handle;
    }

    /**
     * @return MessageEntry */
    public function message(OperationContext $context, LockedMessage $message): array
    {
        $entry = $this->entry($context, $message);

        if (! $entry['row'] instanceof Message || ! isset($entry['locked'])) {
            throw new LogicException('Expected a message handle.');
        }

        return $entry;
    }

    /** @param list<LockedChannel> $channels */
    public function readScope(OperationContext $context, array $channels): MessageReadLockScope
    {
        $this->assertLive($context);

        if ($channels === [] || count($channels) > 500) {
            throw new LogicException('Operation read scope requires 1..500 channel handles.');
        }
        $snapshots = [];
        foreach ($channels as $channel) {
            $this->requireChannel($channel);
            $this->channel($context, $channel);
            $snapshots[$channel->snapshot->id->value] = $channel->snapshot;
        }
        ksort($snapshots, SORT_STRING);

        return $this->epochs->issue($this->storage->transactions->connection($context->space()), $context->space(), array_values($snapshots));
    }

    private function requireChannel(mixed $channel): void
    {
        if (! $channel instanceof LockedChannel) {
            throw new LogicException('Expected a server-issued channel handle.');
        }
    }

    /**
     * @return HandleEntry */
    private function entry(OperationContext $context, object $handle): array
    {
        $this->assertLive($context);
        $entry = $this->handles[$handle] ?? throw new LogicException('Unknown or stale operation handle.');

        if ($entry['context'] !== $context) {
            throw new LogicException('Foreign operation handle.');
        }
        $authority = $this->epochs->validate($entry['scope']);

        if ($authority['space']->value !== $context->space()->value || $authority['connection'] !== $this->storage->transactions->connection($context->space())) {
            throw new LogicException('Foreign handle space or connection.');
        }

        if (isset($entry['locked'])) {
            $this->channel($context, $entry['locked']);
        }

        return $entry;
    }
}
