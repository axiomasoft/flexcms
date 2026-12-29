<?php

declare(strict_types=1);

namespace Chatom\Events\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Events\Enums\EventRecipientPolicy;
use Chatom\Events\EventFamily;
use Chatom\Messages\Internal\Reads\ReadStorage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use Generator;
use Packman\Attributes\Internal;

/** Current authorization only; a captured actor is identity, never a retained grant. */
#[Internal]
final readonly class EventAuthorization
{
    public function __construct(private ChannelAccess $access, private ReadStorage $storage, private TenantContext $tenants) {}

    /** @param array<string, mixed> $metadata */
    public function producer(OperationContext $context, array $metadata): bool
    {
        $channel = $metadata['channel_id'] ?? null;

        return $this->scope($context->space(), $metadata)
            && ($channel === null || (is_string($channel) && $this->access->view($context->space(), ChannelId::from($channel), $context->actor())));
    }

    /** @param array<string, mixed> $metadata */
    public function scope(SpaceId $space, array $metadata): bool
    {
        return ($metadata['space'] ?? null) === $space->value && ($metadata['tenant'] ?? null) === $this->tenants->current()?->value;
    }

    /** @param array<string, mixed> $metadata */
    public function recipient(SpaceId $space, array $metadata, ActorRef $actor): bool
    {
        if (! $this->scope($space, $metadata)) {
            return false;
        }
        $policyKey = $metadata['policy'] ?? null;

        if (! is_string($policyKey)) {
            return false;
        }
        $policy = EventRecipientPolicy::tryFrom($policyKey);

        if ($policy === EventRecipientPolicy::Actor) {
            $origin = $metadata['actor'] ?? null;

            if (! is_array($origin) || ($origin['type'] ?? null) !== $actor->type || ($origin['id'] ?? null) !== $actor->id) {
                return false;
            }
            $channel = $metadata['channel_id'] ?? null;

            return $channel === null || (is_string($channel) && $this->storage->query($space, 'members')->where('channel_id', $channel)
                ->where('actor_type', $actor->type)->where('actor_id', $actor->id)->whereNull('left_at')->exists()
                && $this->access->view($space, ChannelId::from($channel), $actor));
        }
        $channel = $metadata['channel_id'] ?? null;

        if (! is_string($channel) || ! $this->storage->query($space, 'members')
            ->where('channel_id', $channel)->where('actor_type', $actor->type)->where('actor_id', $actor->id)
            ->whereNull('left_at')->exists() || ! $this->access->view($space, ChannelId::from($channel), $actor)) {
            return false;
        }

        return $policy === EventRecipientPolicy::Channel || ($policy === EventRecipientPolicy::Moderators
            && $this->access->decide($space, ChannelId::from($channel), $actor, ChannelAction::DeleteAnyMessage)->allowed);
    }

    /** Metadata-only hide tombstones remain safe after the post becomes invisible.
     * @param  array<string, mixed>  $envelope
     */
    public function sharedVisible(SpaceId $space, ?string $channel, array $envelope, EventFamily $family): bool
    {
        if ($channel === null || ! $this->storage->query($space, 'channels')->where('id', $channel)->whereNull('deleted_at')->exists()) {
            return false;
        }

        $data = $envelope['data'] ?? null;

        if (! is_array($data)) {
            return false;
        }

        if ($family->metadataTombstone) {
            return true;
        }
        foreach (['message_id', 'first_message_id', 'accepted_message_id', 'previous_accepted_message_id'] as $field) {
            $id = $data[$field] ?? null;

            if ($id !== null && ! $this->storage->query($space, 'messages')->where('id', $id)->where('channel_id', $channel)
                ->whereNull('deleted_at')->whereNotIn('status', ['hidden', 'pending'])->exists()) {
                return false;
            }
        }

        return true;
    }

    /** Bounded roster pages; re-check each identity immediately before calling its handler.
     * @return Generator<int, ActorRef>
     */
    public function roster(SpaceId $space, string $channel): Generator
    {
        $after = null;
        do {
            $query = $this->storage->query($space, 'members')->where('channel_id', $channel)->whereNull('left_at')
                ->orderBy('id')->limit(100);

            if ($after !== null) {
                $query->where('id', '>', $after);
            }
            $rows = $query->get(['id', 'actor_type', 'actor_id']);
            foreach ($rows as $row) {
                $after = $row->id;
                yield ActorRef::of(Values::string($row->actor_type), Values::string($row->actor_id));
            }
        } while (count($rows) === 100);
    }
}
