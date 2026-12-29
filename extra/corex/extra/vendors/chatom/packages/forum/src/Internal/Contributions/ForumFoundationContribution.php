<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Contributions;

use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Diagnostics\Data\HealthCheckDefinition;
use Chatom\Forum\Audit\Internal\ForumFlagAuditConsumer;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\ForumSpaceProvider;
use Chatom\Forum\Internal\Events\ForumEventCatalogue;
use Chatom\Forum\Internal\Events\RecordForumEvents;
use Chatom\Forum\Internal\ForumContextHealthCheck;
use Chatom\Forum\Internal\Pipeline\ContentLimitsStage;
use Chatom\Forum\Internal\Pipeline\LockForumChannel;
use Chatom\Forum\Internal\Pipeline\LockPostAuthority;
use Chatom\Forum\Internal\Pipeline\RecordForumAudit;
use Chatom\Forum\Internal\Plugin\ForumPurgeMember;
use Chatom\Forum\Internal\Schema\ForumSchemaComponent;
use Chatom\Forum\Internal\Sections\ForumContentLimitsSection;
use Chatom\Forum\Internal\Sections\ForumHttpSection;
use Chatom\Forum\Internal\Sections\ForumModerationSection;
use Chatom\Forum\Internal\Sections\ForumSection;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Topics\Enums\ForumAction;
use Chatom\Http\EndpointGroups;
use Chatom\Http\RouteContribution;
use Chatom\Members\Enums\MemberRole;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Data\OutboxConsumerDefinition;
use Chatom\Plugins\Data\ConfigSectionDefinition;
use Chatom\Plugins\Data\PurgeMemberDefinition;
use Chatom\Plugins\Data\SchemaDefinition;
use Chatom\Plugins\Data\SpaceDefinition;
use Chatom\Plugins\PluginRegistrar;
use Packman\Attributes\Internal;

/** Config, schema, space, channel type, routes, health and the shared forum stages. */
#[Internal]
final class ForumFoundationContribution
{
    public static function register(PluginRegistrar $registrar, string $packageRoot): void
    {
        foreach (ForumEventCatalogue::families() as $family) {
            $registrar->eventFamily($family);
        }

        $registrar
            ->config(new ConfigSectionDefinition('chatom-forum.http', ForumHttpSection::class))
            ->outboxConsumer(new OutboxConsumerDefinition('chatom.forum.flag-audit', ForumFlagAuditConsumer::class))
            ->config(new ConfigSectionDefinition('chatom-forum', ForumSection::class), new ConfigSectionDefinition('chatom-forum.moderation', ForumModerationSection::class), new ConfigSectionDefinition('chatom-forum.moderation.content_limits', ForumContentLimitsSection::class))
            ->schema(new SchemaDefinition('forum', ForumSchemaComponent::class))
            ->channelType(ForumPlugin::TYPE, self::channelType())
            ->channelActions(ForumAction::class)
            ->space(new SpaceDefinition('forum', ForumSpaceProvider::class, ForumSettings::class, 'space'))
            ->routeGroup(new RouteContribution('chatom.forum.api', $packageRoot.'/routes/api.php', requiresEndpointGroups: [EndpointGroups::CORE_API]))
            ->healthCheck(new HealthCheckDefinition('forum.context', ForumContextHealthCheck::class))
            ->purgeMember(new PurgeMemberDefinition('forum.purge', ForumPurgeMember::class));

        foreach (self::messageStages() as $stage) {
            $registrar->stage($stage);
        }

        $postOperations = [
            ForumPlugin::ACCEPT_ANSWER,
            ForumPlugin::CAST_VOTE,
            ForumPlugin::FLAG_POST,
            ForumPlugin::HIDE_POST,
            ForumPlugin::RESTORE_POST,
            ForumPlugin::RESOLVE_FLAG,
        ];
        $registrar->stage(StageDefinition::make('forum.record-integration-events')
            ->for(...[ForumPlugin::CREATE_TOPIC, ...$postOperations, ForumPlugin::SET_SUBSCRIPTION, ForumPlugin::DELETE_SUBSCRIPTION, ForumPlugin::MARK_READ])
            ->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordForumEvents::class));
        $registrar->stage(StageDefinition::make('forum.lock-post-authority')->for(...$postOperations)->in(Phase::Lock)->handledBy(LockPostAuthority::class));
        $registrar->stage(StageDefinition::make('forum.lock-channel-authority')->for(ForumPlugin::MARK_READ, ForumPlugin::SET_SUBSCRIPTION)->in(Phase::Lock)->handledBy(LockForumChannel::class));
        $registrar->stage(StageDefinition::make('forum.record-audit')->for(ForumPlugin::ACCEPT_ANSWER, ForumPlugin::HIDE_POST, ForumPlugin::RESTORE_POST)->in(Phase::Record)
            ->effects(Effects::Db)->handledBy(RecordForumAudit::class));
    }

    /**
     * @return list<StageDefinition>
     */
    public static function messageStages(): array
    {
        return [
            StageDefinition::make('forum.content-limits')->for('message.send', 'message.edit')->in(Phase::Validate)
                ->onlyFor(channelType: ForumPlugin::TYPE)->handledBy(ContentLimitsStage::class),
        ];
    }

    /**
     * The threaded, moderated topic: threads on, reactions on, a slow-mode floor to curb floods, and
     * a moderation-leaning grant matrix where only owners and moderators delete any message or lock the channel
     * (UpdateChannel). The host may still override it under `chatom.channel_types.forum_topic`.
     */
    public static function channelType(): ChannelTypeDefinition
    {
        return new ChannelTypeDefinition(
            typingEvents: true,
            readEvents: true,
            reactions: true,
            threads: true,
            slowModeSeconds: 5,
            grants: self::grants(),
        );
    }

    /**
     * Role => list of grant keys for forum_topic, built from core's ChannelAction and the forum's own ForumAction, so
     * an enum-case rename propagates by construction.
     *
     * @return array<string, array<int, string>>
     */
    private static function grants(): array
    {
        return [
            MemberRole::Owner->value => self::values([...ChannelAction::cases(), ...ForumAction::cases()]),
            MemberRole::Moderator->value => self::values([
                ChannelAction::SendMessage,
                ChannelAction::EditOwnMessage,
                ChannelAction::DeleteOwnMessage,
                ChannelAction::DeleteAnyMessage,
                ChannelAction::UpdateChannel,
                ChannelAction::RemoveMembers,
                ChannelAction::PinMessage,
                ChannelAction::MuteMembers,
                ChannelAction::AddReaction,
                ChannelAction::InteractWithExtension,
                ForumAction::CreateTopic,
                ForumAction::AcceptAnswer,
                ForumAction::ManageTags,
            ]),
            MemberRole::Member->value => self::values([
                ChannelAction::SendMessage,
                ChannelAction::EditOwnMessage,
                ChannelAction::DeleteOwnMessage,
                ChannelAction::AddReaction,
                ChannelAction::InteractWithExtension,
                ForumAction::CreateTopic,
                ForumAction::AcceptAnswer,
            ]),
            MemberRole::Guest->value => self::values([
                ChannelAction::AddReaction,
            ]),
        ];
    }

    /**
     * @param  array<int, ChannelAction|ForumAction>  $actions
     * @return array<int, string>
     */
    private static function values(array $actions): array
    {
        return array_map(
            static fn (ChannelAction|ForumAction $action): string => $action->value,
            $actions,
        );
    }
}
