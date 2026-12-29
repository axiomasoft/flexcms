<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal;

use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Members\Enums\MemberRole;
use Packman\Attributes\Internal;

/**
 * Typed source of truth for the default channel-type presets. The
 * grant matrices are built FROM the ChannelAction and MemberRole enums rather
 * than from magic strings, so renaming or removing an enum case propagates here
 * by construction (no stale literals to chase). The config remains the OVERRIDE
 * surface: an application redefines a preset or adds a custom type there, while
 * these four defaults (messaging/direct/team/support) live in typed PHP.
 *
 * Why grants are the typed-config win and id-strategy / driver are not:
 * grants range over CLOSED sets — the finite MemberRole and ChannelAction enums
 * — so an enum is the natural source of truth and a typed grant matrix catches
 * typos at the boundary. By contrast
 * the swappable `drivers` are OPEN registries: a consumer registers its own
 * strategy or extends ChatManager with a new driver, so an enum there would
 * wrongly close an extension point. Hence no IdStrategyType / DriverType enum.
 */
#[Internal]
final class ChannelTypePresets
{
    /**
     * The four built-in channel-type definitions keyed by type name. Messaging
     * and direct channels share flat-chat grants; configuration only overrides
     * or extends this map.
     *
     * @return array<string, ChannelTypeDefinition>
     */
    public static function definitions(): array
    {
        return [
            'messaging' => self::messaging(),
            'direct' => self::messaging(),
            'team' => self::team(),
            'support' => self::support(),
        ];
    }

    /**
     * Open social messaging: everyone talks, moderators police the channel.
     */
    private static function messaging(): ChannelTypeDefinition
    {
        return new ChannelTypeDefinition(
            typingEvents: true,
            readEvents: true,
            reactions: true,
            threads: false,
            slowModeSeconds: 0,
            grants: self::messagingGrants(),
        );
    }

    /**
     * Team space: like messaging, but members may also invite teammates and
     * moderators get the full management surface; threads are enabled.
     */
    private static function team(): ChannelTypeDefinition
    {
        return new ChannelTypeDefinition(
            typingEvents: true,
            readEvents: true,
            reactions: true,
            threads: true,
            slowModeSeconds: 0,
            grants: self::teamGrants(),
        );
    }

    /**
     * Support / helpdesk: moderators (agents) can remove any message and
     * throttle the channel; reactions are off and a slow-mode floor curbs floods.
     */
    private static function support(): ChannelTypeDefinition
    {
        return new ChannelTypeDefinition(
            typingEvents: true,
            readEvents: true,
            reactions: false,
            threads: false,
            slowModeSeconds: 5,
            grants: self::supportGrants(),
        );
    }

    /**
     * @return array<string, array<int, string>>
     */
    private static function messagingGrants(): array
    {
        return self::grantsFor([
            MemberRole::Owner->value => self::allActions(),
            MemberRole::Moderator->value => [
                ChannelAction::SendMessage,
                ChannelAction::EditOwnMessage,
                ChannelAction::DeleteOwnMessage,
                ChannelAction::DeleteAnyMessage,
                ChannelAction::RemoveMembers,
                ChannelAction::PinMessage,
                ChannelAction::MuteMembers,
                ChannelAction::AddReaction,
                ChannelAction::InteractWithExtension,
            ],
            MemberRole::Member->value => [
                ChannelAction::SendMessage,
                ChannelAction::EditOwnMessage,
                ChannelAction::DeleteOwnMessage,
                ChannelAction::AddReaction,
                ChannelAction::InteractWithExtension,
            ],
            MemberRole::Guest->value => [
                ChannelAction::SendMessage,
                ChannelAction::AddReaction,
                ChannelAction::InteractWithExtension,
            ],
        ]);
    }

    /**
     * @return array<string, array<int, string>>
     */
    private static function teamGrants(): array
    {
        return self::grantsFor([
            MemberRole::Owner->value => self::allActions(),
            MemberRole::Moderator->value => [
                ChannelAction::SendMessage,
                ChannelAction::EditOwnMessage,
                ChannelAction::DeleteOwnMessage,
                ChannelAction::DeleteAnyMessage,
                ChannelAction::AddMembers,
                ChannelAction::RemoveMembers,
                ChannelAction::PinMessage,
                ChannelAction::MuteMembers,
                ChannelAction::AddReaction,
                ChannelAction::InteractWithExtension,
            ],
            MemberRole::Member->value => [
                ChannelAction::SendMessage,
                ChannelAction::EditOwnMessage,
                ChannelAction::DeleteOwnMessage,
                ChannelAction::AddMembers,
                ChannelAction::AddReaction,
                ChannelAction::InteractWithExtension,
            ],
            MemberRole::Guest->value => [
                ChannelAction::SendMessage,
                ChannelAction::AddReaction,
                ChannelAction::InteractWithExtension,
            ],
        ]);
    }

    /**
     * @return array<string, array<int, string>>
     */
    private static function supportGrants(): array
    {
        return self::grantsFor([
            MemberRole::Owner->value => self::allActions(),
            MemberRole::Moderator->value => [
                ChannelAction::SendMessage,
                ChannelAction::EditOwnMessage,
                ChannelAction::DeleteOwnMessage,
                ChannelAction::DeleteAnyMessage,
                ChannelAction::RemoveMembers,
                ChannelAction::PinMessage,
                ChannelAction::MuteMembers,
                ChannelAction::AddReaction,
                ChannelAction::InteractWithExtension,
            ],
            MemberRole::Member->value => [
                ChannelAction::SendMessage,
                ChannelAction::EditOwnMessage,
                ChannelAction::DeleteOwnMessage,
                ChannelAction::InteractWithExtension,
            ],
            MemberRole::Guest->value => [
                ChannelAction::SendMessage,
            ],
        ]);
    }

    /**
     * Every ChannelAction — the owner's full grant set in every preset. Derived
     * from the enum, so a new case automatically widens the owner grant.
     *
     * @return array<int, ChannelAction>
     */
    private static function allActions(): array
    {
        return ChannelAction::cases();
    }

    /**
     * Lower a role => list<ChannelAction> map to the config-shaped role-value =>
     * list<action-value> matrix that ChannelTypeDefinition stores.
     *
     * @param  array<string, array<int, ChannelAction>>  $matrix
     * @return array<string, array<int, string>>
     */
    private static function grantsFor(array $matrix): array
    {
        return array_map(
            static fn (array $actions): array => array_map(
                static fn (ChannelAction $action): string => $action->value,
                $actions,
            ),
            $matrix,
        );
    }
}
