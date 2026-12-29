<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Channels\Internal\Pipeline\AuthorizeChannelMutation;
use Chatom\Channels\Internal\Pipeline\LockChannelTransition;
use Chatom\Channels\Internal\Pipeline\PersistChannelArchive;
use Chatom\Channels\Internal\Pipeline\PersistChannelDelete;
use Chatom\Channels\Internal\Pipeline\PersistChannelUnarchive;
use Chatom\Channels\Internal\Pipeline\PersistChannelUpdate;
use Chatom\Channels\Internal\Pipeline\PersistDirectChannel;
use Chatom\Channels\Internal\Pipeline\PersistNewChannel;
use Chatom\Channels\Internal\Pipeline\ValidateChannelType;
use Chatom\Channels\Internal\Pipeline\ValidateDirectSupported;
use Chatom\Documents\Internal\Pipeline\ApplyNodeAction;
use Chatom\Documents\Internal\Pipeline\AuthorizeInteraction;
use Chatom\Documents\Internal\Pipeline\LockMessageChannel;
use Chatom\Documents\Internal\Pipeline\NodeActionReceipts;
use Chatom\Documents\Internal\Pipeline\ResolveNode;
use Chatom\Members\Internal\Pipeline\AuthorizeMembershipChange;
use Chatom\Members\Internal\Pipeline\LockMembership;
use Chatom\Members\Internal\Pipeline\PersistMembershipAdd;
use Chatom\Members\Internal\Pipeline\PersistMembershipMute;
use Chatom\Members\Internal\Pipeline\PersistMembershipRemove;
use Chatom\Members\Internal\Pipeline\PersistMembershipRole;
use Chatom\Members\Internal\Pipeline\PersistMembershipUnmute;
use Chatom\Messages\Internal\Pipeline\ApplyContentFilters;
use Chatom\Messages\Internal\Pipeline\AttachNodes;
use Chatom\Messages\Internal\Pipeline\AuthorizeMessageDelete;
use Chatom\Messages\Internal\Pipeline\AuthorizeMessageUpdate;
use Chatom\Messages\Internal\Pipeline\AuthorizeSender;
use Chatom\Messages\Internal\Pipeline\EnforceRateLimit;
use Chatom\Messages\Internal\Pipeline\LockChannel;
use Chatom\Messages\Internal\Pipeline\LockMessage;
use Chatom\Messages\Internal\Pipeline\MarkDeletedRetention;
use Chatom\Messages\Internal\Pipeline\NotifyOfflineMembers;
use Chatom\Messages\Internal\Pipeline\ParseMentions;
use Chatom\Messages\Internal\Pipeline\PersistMentions;
use Chatom\Messages\Internal\Pipeline\PersistMessage;
use Chatom\Messages\Internal\Pipeline\PersistMessageDelete;
use Chatom\Messages\Internal\Pipeline\PersistMessageEdit;
use Chatom\Messages\Internal\Pipeline\ReconcileNodes;
use Chatom\Messages\Internal\Pipeline\RecordOfflinePush;
use Chatom\Messages\Internal\Pipeline\ResolveDocument;
use Chatom\Messages\Internal\Pipeline\ResolveEditDocument;
use Chatom\Messages\Internal\Pipeline\SendMessageReceipts;
use Chatom\Messages\Internal\Pipeline\ValidateContent;
use Chatom\Messages\Internal\Pipeline\ValidateEdit;
use Chatom\Messages\Internal\Pipeline\ValidateLength;
use Chatom\Messages\Internal\Pipeline\ValidateReferences;
use Chatom\Notifications\Internal\CapturePushDispatchPolicy;
use Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents;
use Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Pins\Internal\Pipeline\AuthorizePin;
use Chatom\Pins\Internal\Pipeline\LockPin;
use Chatom\Pins\Internal\Pipeline\PersistPin;
use Chatom\Pins\Internal\Pipeline\PersistUnpin;
use Chatom\Reactions\Internal\Pipeline\AuthorizeReaction;
use Chatom\Reactions\Internal\Pipeline\LockReaction;
use Chatom\Reactions\Internal\Pipeline\PersistReactionAdd;
use Chatom\Reactions\Internal\Pipeline\PersistReactionRemove;
use Chatom\ReadState\Internal\Pipeline\AdvanceReadWatermark;
use Chatom\ReadState\Internal\Pipeline\LockReader;
use Packman\Attributes\Internal;

#[Internal]
final class CoreOperations
{
    /** @return list<OperationChain> */
    public static function definitions(): array
    {
        $operations = [
            new OperationChain(
                id: 'message.send',
                stages: [
                    StageDefinition::make('core.resolve-document')->in(Phase::Prepare)->effects(Effects::None)->handledBy(ResolveDocument::class),
                    StageDefinition::make('core.authorize-sender')->in(Phase::Authorize)->effects(Effects::None)->handledBy(AuthorizeSender::class),
                    StageDefinition::make('core.validate-content')->in(Phase::Validate)->effects(Effects::None)->handledBy(ValidateContent::class),
                    StageDefinition::make('core.validate-length')->in(Phase::Validate)->effects(Effects::None)->handledBy(ValidateLength::class),
                    StageDefinition::make('core.validate-references')->in(Phase::Validate)->effects(Effects::None)->handledBy(ValidateReferences::class),
                    StageDefinition::make('core.parse-mentions')->in(Phase::Validate)->effects(Effects::None)->handledBy(ParseMentions::class),
                    StageDefinition::make('core.content-filters')->in(Phase::Validate)->effects(Effects::None)->handledBy(ApplyContentFilters::class),
                    // The final payload, after every contributed normalization: no stage may run between or after these.
                    StageDefinition::make('core.validate-final-content')->in(Phase::Validate)->effects(Effects::None)->handledBy(ValidateContent::class),
                    StageDefinition::make('core.validate-final-length')->in(Phase::Validate)->effects(Effects::None)->handledBy(ValidateLength::class),
                    StageDefinition::make('core.validate-final-references')->in(Phase::Validate)->effects(Effects::None)->handledBy(ValidateReferences::class),
                    // Re-derives the mention list PersistMentions stores from the final document and rejects unknown actor types in it.
                    StageDefinition::make('core.validate-final-mentions')->in(Phase::Validate)->effects(Effects::None)->handledBy(ParseMentions::class),
                    // Fixed-count admission cache calls; the host cache driver must configure finite I/O timeouts.
                    StageDefinition::make('core.rate-limit')->in(Phase::Validate)->effects(Effects::Admission)->handledBy(EnforceRateLimit::class),
                    StageDefinition::make('core.lock-channel')->in(Phase::Lock)->effects(Effects::Db)->handledBy(LockChannel::class),
                    StageDefinition::make('core.reauthorize-sender')->in(Phase::Reauthorize)->effects(Effects::None)->handledBy(AuthorizeSender::class),
                    StageDefinition::make('core.capture-push-policy')->in(Phase::Reauthorize)->effects(Effects::None)->handledBy(CapturePushDispatchPolicy::class),
                    StageDefinition::make('core.persist-message')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistMessage::class),
                    StageDefinition::make('core.persist-mentions')->in(Phase::Project)->effects(Effects::Db)->handledBy(PersistMentions::class),
                    StageDefinition::make('core.attach-nodes')->in(Phase::Project)->effects(Effects::Db)->handledBy(AttachNodes::class),
                    StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                    StageDefinition::make('core.record-offline-push')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOfflinePush::class),
                    StageDefinition::make('core.notify-offline')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(NotifyOfflineMembers::class),
                    StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
                ],
                receipts: SendMessageReceipts::class,
                terminal: ['core.validate-final-content', 'core.validate-final-length', 'core.validate-final-references', 'core.validate-final-mentions', 'core.rate-limit', 'core.record-outbox', 'core.record-offline-push'],
            ),
            new OperationChain(id: 'message.edit', stages: [
                StageDefinition::make('core.resolve-document')->in(Phase::Prepare)->effects(Effects::None)->handledBy(ResolveEditDocument::class),
                StageDefinition::make('core.authorize-edit')->in(Phase::Authorize)->effects(Effects::None)->handledBy(AuthorizeMessageUpdate::class),
                StageDefinition::make('core.validate-edit')->in(Phase::Validate)->effects(Effects::None)->handledBy(ValidateEdit::class),
                StageDefinition::make('core.validate-final-edit')->in(Phase::Validate)->effects(Effects::None)->handledBy(ValidateEdit::class),
                StageDefinition::make('core.lock-message')->in(Phase::Lock)->effects(Effects::Db)->handledBy(LockMessage::class),
                StageDefinition::make('core.reauthorize-edit')->in(Phase::Reauthorize)->effects(Effects::None)->handledBy(AuthorizeMessageUpdate::class),
                StageDefinition::make('core.persist-edit')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistMessageEdit::class),
                StageDefinition::make('core.reconcile-nodes')->in(Phase::Project)->effects(Effects::Db)->handledBy(ReconcileNodes::class),
                StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
            ], terminal: ['core.validate-final-edit']),
            new OperationChain(id: 'message.delete', stages: [
                StageDefinition::make('core.authorize-delete')->in(Phase::Authorize)->effects(Effects::None)->handledBy(AuthorizeMessageDelete::class),
                StageDefinition::make('core.lock-message')->in(Phase::Lock)->effects(Effects::Db)->handledBy(LockMessage::class),
                StageDefinition::make('core.reauthorize-delete')->in(Phase::Reauthorize)->effects(Effects::None)->handledBy(AuthorizeMessageDelete::class),
                StageDefinition::make('core.persist-delete')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistMessageDelete::class),
                StageDefinition::make('core.mark-retention')->in(Phase::Project)->effects(Effects::Db)->handledBy(MarkDeletedRetention::class),
                StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
            ]),
            new OperationChain(id: 'reaction.add', stages: [
                StageDefinition::make('core.authorize-reaction')->in(Phase::Authorize)->effects(Effects::None)->handledBy(AuthorizeReaction::class),
                StageDefinition::make('core.lock-reaction')->in(Phase::Lock)->effects(Effects::Db)->handledBy(LockReaction::class),
                StageDefinition::make('core.reauthorize-reaction')->in(Phase::Reauthorize)->effects(Effects::None)->handledBy(AuthorizeReaction::class),
                StageDefinition::make('core.persist-reaction')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistReactionAdd::class),
                StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
            ]),
            new OperationChain(id: 'reaction.remove', stages: [
                StageDefinition::make('core.authorize-reaction')->in(Phase::Authorize)->effects(Effects::None)->handledBy(AuthorizeReaction::class),
                StageDefinition::make('core.lock-reaction')->in(Phase::Lock)->effects(Effects::Db)->handledBy(LockReaction::class),
                StageDefinition::make('core.reauthorize-reaction')->in(Phase::Reauthorize)->effects(Effects::None)->handledBy(AuthorizeReaction::class),
                StageDefinition::make('core.persist-reaction')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistReactionRemove::class),
                StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
            ]),
            new OperationChain(id: 'pin.add', stages: [
                StageDefinition::make('core.authorize-pin')->in(Phase::Authorize)->effects(Effects::None)->handledBy(AuthorizePin::class),
                StageDefinition::make('core.lock-pin')->in(Phase::Lock)->effects(Effects::Db)->handledBy(LockPin::class),
                StageDefinition::make('core.reauthorize-pin')->in(Phase::Reauthorize)->effects(Effects::None)->handledBy(AuthorizePin::class),
                StageDefinition::make('core.persist-pin')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistPin::class),
                StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
            ]),
            new OperationChain(id: 'pin.remove', stages: [
                StageDefinition::make('core.authorize-pin')->in(Phase::Authorize)->effects(Effects::None)->handledBy(AuthorizePin::class),
                StageDefinition::make('core.lock-pin')->in(Phase::Lock)->effects(Effects::Db)->handledBy(LockPin::class),
                StageDefinition::make('core.reauthorize-pin')->in(Phase::Reauthorize)->effects(Effects::None)->handledBy(AuthorizePin::class),
                StageDefinition::make('core.persist-pin')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistUnpin::class),
                StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
            ]),
            new OperationChain(id: 'read.mark', stages: [
                StageDefinition::make('core.lock-reader')->in(Phase::Lock)->effects(Effects::Db)->handledBy(LockReader::class),
                StageDefinition::make('core.advance-watermark')->in(Phase::Persist)->effects(Effects::Db)->handledBy(AdvanceReadWatermark::class),
                StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
            ]),
            new OperationChain(id: 'channel.create', stages: [
                StageDefinition::make('core.validate-channel-type')->in(Phase::Validate)->effects(Effects::None)->handledBy(ValidateChannelType::class),
                StageDefinition::make('core.persist-channel')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistNewChannel::class),
                StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
            ]),
            new OperationChain(id: 'channel.open-direct', stages: [
                StageDefinition::make('core.validate-direct')->in(Phase::Validate)->effects(Effects::None)->handledBy(ValidateDirectSupported::class),
                StageDefinition::make('core.persist-direct')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistDirectChannel::class),
                StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
            ]),
            new OperationChain(id: 'channel.update', stages: [
                StageDefinition::make('core.authorize-channel')->in(Phase::Authorize)->effects(Effects::None)->handledBy(AuthorizeChannelMutation::class),
                StageDefinition::make('core.lock-channel-transition')->in(Phase::Lock)->effects(Effects::Db)->handledBy(LockChannelTransition::class),
                StageDefinition::make('core.reauthorize-channel')->in(Phase::Reauthorize)->effects(Effects::None)->handledBy(AuthorizeChannelMutation::class),
                StageDefinition::make('core.persist-channel-update')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistChannelUpdate::class),
                StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
            ]),
            new OperationChain(id: 'channel.archive', stages: [
                StageDefinition::make('core.authorize-channel')->in(Phase::Authorize)->effects(Effects::None)->handledBy(AuthorizeChannelMutation::class),
                StageDefinition::make('core.lock-channel-transition')->in(Phase::Lock)->effects(Effects::Db)->handledBy(LockChannelTransition::class),
                StageDefinition::make('core.reauthorize-channel')->in(Phase::Reauthorize)->effects(Effects::None)->handledBy(AuthorizeChannelMutation::class),
                StageDefinition::make('core.persist-channel-archive')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistChannelArchive::class),
                StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
            ]),
            new OperationChain(id: 'channel.unarchive', stages: [
                StageDefinition::make('core.authorize-channel')->in(Phase::Authorize)->effects(Effects::None)->handledBy(AuthorizeChannelMutation::class),
                StageDefinition::make('core.lock-channel-transition')->in(Phase::Lock)->effects(Effects::Db)->handledBy(LockChannelTransition::class),
                StageDefinition::make('core.reauthorize-channel')->in(Phase::Reauthorize)->effects(Effects::None)->handledBy(AuthorizeChannelMutation::class),
                StageDefinition::make('core.persist-channel-unarchive')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistChannelUnarchive::class),
                StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
            ]),
            new OperationChain(id: 'channel.delete', stages: [
                StageDefinition::make('core.authorize-channel')->in(Phase::Authorize)->effects(Effects::None)->handledBy(AuthorizeChannelMutation::class),
                StageDefinition::make('core.lock-channel-transition')->in(Phase::Lock)->effects(Effects::Db)->handledBy(LockChannelTransition::class),
                StageDefinition::make('core.reauthorize-channel')->in(Phase::Reauthorize)->effects(Effects::None)->handledBy(AuthorizeChannelMutation::class),
                StageDefinition::make('core.persist-channel-delete')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistChannelDelete::class),
                StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
            ]),
            new OperationChain(id: 'member.add', stages: [
                StageDefinition::make('core.authorize-membership')->in(Phase::Authorize)->effects(Effects::None)->handledBy(AuthorizeMembershipChange::class),
                StageDefinition::make('core.lock-membership')->in(Phase::Lock)->effects(Effects::Db)->handledBy(LockMembership::class),
                StageDefinition::make('core.reauthorize-membership')->in(Phase::Reauthorize)->effects(Effects::None)->handledBy(AuthorizeMembershipChange::class),
                StageDefinition::make('core.persist-membership-add')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistMembershipAdd::class),
                StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
            ]),
            new OperationChain(id: 'member.remove', stages: [
                StageDefinition::make('core.authorize-membership')->in(Phase::Authorize)->effects(Effects::None)->handledBy(AuthorizeMembershipChange::class),
                StageDefinition::make('core.lock-membership')->in(Phase::Lock)->effects(Effects::Db)->handledBy(LockMembership::class),
                StageDefinition::make('core.reauthorize-membership')->in(Phase::Reauthorize)->effects(Effects::None)->handledBy(AuthorizeMembershipChange::class),
                StageDefinition::make('core.persist-membership-remove')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistMembershipRemove::class),
                StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
            ]),
            new OperationChain(id: 'member.change-role', stages: [
                StageDefinition::make('core.authorize-membership')->in(Phase::Authorize)->effects(Effects::None)->handledBy(AuthorizeMembershipChange::class),
                StageDefinition::make('core.lock-membership')->in(Phase::Lock)->effects(Effects::Db)->handledBy(LockMembership::class),
                StageDefinition::make('core.reauthorize-membership')->in(Phase::Reauthorize)->effects(Effects::None)->handledBy(AuthorizeMembershipChange::class),
                StageDefinition::make('core.persist-membership-change-role')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistMembershipRole::class),
                StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
            ]),
            new OperationChain(id: 'member.mute', stages: [
                StageDefinition::make('core.authorize-membership')->in(Phase::Authorize)->effects(Effects::None)->handledBy(AuthorizeMembershipChange::class),
                StageDefinition::make('core.lock-membership')->in(Phase::Lock)->effects(Effects::Db)->handledBy(LockMembership::class),
                StageDefinition::make('core.reauthorize-membership')->in(Phase::Reauthorize)->effects(Effects::None)->handledBy(AuthorizeMembershipChange::class),
                StageDefinition::make('core.persist-membership-mute')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistMembershipMute::class),
                StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
            ]),
            new OperationChain(id: 'member.unmute', stages: [
                StageDefinition::make('core.authorize-membership')->in(Phase::Authorize)->effects(Effects::None)->handledBy(AuthorizeMembershipChange::class),
                StageDefinition::make('core.lock-membership')->in(Phase::Lock)->effects(Effects::Db)->handledBy(LockMembership::class),
                StageDefinition::make('core.reauthorize-membership')->in(Phase::Reauthorize)->effects(Effects::None)->handledBy(AuthorizeMembershipChange::class),
                StageDefinition::make('core.persist-membership-unmute')->in(Phase::Persist)->effects(Effects::Db)->handledBy(PersistMembershipUnmute::class),
                StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
            ]),
            new OperationChain(id: 'node.act', stages: [
                StageDefinition::make('core.authorize-interaction')->in(Phase::Authorize)->effects(Effects::None)->handledBy(AuthorizeInteraction::class),
                StageDefinition::make('core.resolve-node')->in(Phase::Validate)->effects(Effects::None)->handledBy(ResolveNode::class),
                StageDefinition::make('core.lock-channel')->in(Phase::Lock)->effects(Effects::Db)->handledBy(LockMessageChannel::class),
                StageDefinition::make('core.reauthorize-interaction')->in(Phase::Reauthorize)->effects(Effects::None)->handledBy(AuthorizeInteraction::class),
                StageDefinition::make('core.apply-node-action')->in(Phase::Persist)->effects(Effects::Db)->handledBy(ApplyNodeAction::class),
                StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
            ], receipts: NodeActionReceipts::class),
        ];

        return array_map(static fn (OperationChain $operation): OperationChain => new OperationChain(
            $operation->id, $operation->stages, $operation->receipts,
            array_values(array_unique([...$operation->terminal, 'core.record-outbox'])), $operation->owner,
        ), $operations);
    }
}
