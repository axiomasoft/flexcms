<?php

declare(strict_types=1);

namespace Chatom\Members\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Events\MemberAdded;
use Chatom\Members\Events\MemberRemoved;
use Chatom\Members\Events\MemberRoleChanged;
use Chatom\Members\Internal\Data\MembershipInput;
use Chatom\Members\Internal\Data\MembershipTransitionResult;
use Chatom\Members\Internal\Enums\MembershipTransitionCode;
use Chatom\Members\Internal\Views\MemberViewMapper;
use Chatom\Members\Models\ChannelMember;
use Chatom\Members\Pipeline\MembershipMutation;
use Chatom\Operations\Internal\Pipeline\Facts\OutboxIntents;
use Chatom\Operations\Internal\Pipeline\Facts\PendingEvents;
use Chatom\Operations\Internal\Pipeline\Facts\PendingProjections;
use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Outbox\Enums\OutboxEvent;
use DateTimeImmutable;
use Packman\Attributes\Internal;

/** Membership transitions preserve their repository outcomes and creation-only facts. */
#[Internal]
final readonly class MembershipMutations
{
    public function __construct(private ChannelRepository $channels, private MemberViewMapper $views) {}

    public function apply(OperationContext $context, string $verb): void
    {
        $input = $context->command();
        assert($input instanceof MembershipInput);

        if ($context->has(TransitionOutcome::class)) {
            $context->markUnchanged();

            return;
        }
        $locked = $context->get(LockedMembership::class)->context;
        $result = match ($verb) {
            'add' => $this->channels->transitionMembershipAdd(context: $locked, role: $input->role ?? MemberRole::Member),
            'remove' => $this->channels->transitionMembershipRemove(context: $locked),
            'change-role' => $input->expectedRevision === null
                ? MembershipTransitionResult::rejected(MembershipTransitionCode::InvalidIntent)
                : $this->channels->transitionMembershipRole(context: $locked, role: $input->role ?? MemberRole::Member, expectedRevision: $input->expectedRevision),
            // DATETIME on every engine can represent the far-future indefinite mute.
            // Only unmute clears the timestamp; null on mute must not silently unmute.
            default => $this->channels->transitionMembershipMute(context: $locked,
                until: $verb === 'unmute' ? null : ($input->until ?? new DateTimeImmutable('9999-12-31 23:59:59 UTC'))),
        };
        $context->put(new TransitionOutcome($result));

        if ($result->code !== MembershipTransitionCode::Created) {
            $context->markUnchanged();

            return;
        }

        if (in_array($verb, ['mute', 'unmute'], true)) {
            return;
        }
        $userId = $input->member->getChatomId();
        $event = match ($verb) {
            'add' => OutboxEvent::MemberAdded, 'remove' => OutboxEvent::MemberRemoved, default => OutboxEvent::MemberRoleChanged,
        };
        $eventId = $event->value.':'.$context->operationId();
        $member = $result->member;

        if (in_array($verb, ['add', 'remove'], true)) {
            PendingProjections::of($context)->add(fn (): MembershipMutation => new MembershipMutation($input->channelId, (string) $userId, $verb === 'add' ? $input->role ?? MemberRole::Member : null, resolve(ActorDirectory::class)->refOf($input->member)->type, $eventId));
        }
        OutboxIntents::of($context)->add(event: $event, eventId: $eventId, payload: [
            'channel_id' => $input->channelId,
            'member' => get_object_vars(resolve(ActorDirectory::class)->refOf($input->member)),
            ...($verb === 'remove' ? [] : ['role' => ($input->role ?? MemberRole::Member)->value]),
            ...($verb === 'change-role' ? ['previous_role' => ($result->previousRole ?? MemberRole::Member)->value] : []),
        ], topic: $input->channelId, resourceRevision: $member instanceof ChannelMember ? $member->revision : null);

        if ($verb === 'remove') {
            PendingEvents::of($context)->add(fn (): MemberRemoved => new MemberRemoved(space: $context->space(), channel: ChannelId::from($input->channelId), member: resolve(ActorDirectory::class)->refOf($input->member)));

            return;
        }
        assert($member instanceof ChannelMember);
        PendingEvents::of($context)->add(fn (): MemberAdded|MemberRoleChanged => $verb === 'add'
            ? new MemberAdded(space: $context->space(), channel: ChannelId::from($input->channelId), member: $this->views->map($member))
            : new MemberRoleChanged(space: $context->space(), channel: ChannelId::from($input->channelId), member: $this->views->map($member), previousRole: $result->previousRole ?? MemberRole::Member));
    }
}
