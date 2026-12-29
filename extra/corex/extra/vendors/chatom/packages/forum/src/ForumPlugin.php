<?php

declare(strict_types=1);

namespace Chatom\Forum;

use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Forum\Audit\Internal\ForumFlagAuditConsumer;
use Chatom\Forum\Configuration\ForumOptions;
use Chatom\Forum\Diagnostics\ForumDoctorCheck;
use Chatom\Forum\Errors\ForumProblemDefinitions;
use Chatom\Forum\Internal\Contributions\ForumContributions;
use Chatom\Forum\Internal\Contributions\ForumFoundationContribution;
use Chatom\Forum\Internal\Schema\ForumSchemaComponent;
use Chatom\Forum\Internal\Sections\ForumContentLimitsSection;
use Chatom\Forum\Internal\Sections\ForumHttpSection;
use Chatom\Forum\Internal\Sections\ForumModerationSection;
use Chatom\Forum\Internal\Sections\ForumSection;
use Chatom\Forum\Panels\ForumPanelProvider;
use Chatom\Forum\Schema\ForumSchemaSets;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Extensions\Concerns\Composition\ContributesToSlots;
use Packman\Extensions\Concerns\Composition\ProvidesPanels;
use Packman\Extensions\Concerns\Configuration\Configurable;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Concerns\Runtime\ProvidesDiagnostics;
use Packman\Extensions\Contracts\Composition\WithPanels;
use Packman\Extensions\Contracts\Composition\WithSlots;
use Packman\Extensions\Contracts\Configuration\WithConfiguration;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Extensions\Contracts\Runtime\WithDiagnostics;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

/**
 * Forum topics over the chat core: the `forum_topic` channel type and its space, the forum tables, ranking, search and
 * moderation, and the ten forum operations (every write the HTTP API makes). Files use core's MessageFileSource slot
 * when the host enables attachments and binds a file model (`chatom-forum.models`); forum has no attachments dependency.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class ForumPlugin implements ChatomExtension, ExtensionPlugin, WithConfiguration, WithDiagnostics, WithPanels, WithSchema, WithSlots
{
    use Configurable;
    use ContributesToSlots;
    use OwnsSchema;
    use ProvidesDiagnostics;
    use ProvidesPanels;

    public const string ID = 'chatom.forum';

    /** The channel-type name this package owns. */
    public const string TYPE = 'forum_topic';

    public const array CONFIG_SECTIONS = [ForumSection::class, ForumModerationSection::class, ForumContentLimitsSection::class, ForumHttpSection::class];

    public const string CREATE_TOPIC = 'forum.create-topic';

    public const string ACCEPT_ANSWER = 'forum.accept-answer';

    public const string CAST_VOTE = 'forum.cast-vote';

    public const string FLAG_POST = 'forum.flag-post';

    public const string HIDE_POST = 'forum.hide-post';

    public const string RESTORE_POST = 'forum.restore-post';

    public const string RESOLVE_FLAG = 'forum.resolve-flag';

    public const string SET_SUBSCRIPTION = 'forum.set-subscription';

    public const string DELETE_SUBSCRIPTION = 'forum.delete-subscription';

    public const string MARK_READ = 'forum.mark-read';

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest(
            id: 'chatom.forum',
            version: '1.0.0',
            requires: ['chatom.core'],
            resourceRoot: dirname(__FILE__, 2).'/resources',
        );
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        ForumContributions::register($registrar, dirname(__FILE__, 2));
    }

    public function configRoot(): string
    {
        return 'chatom-forum';
    }

    public function defaultConfigPath(): string
    {
        return dirname(__FILE__, 2).'/config/chatom-forum.php';
    }

    public function optionsClass(): string
    {
        return ForumOptions::class;
    }

    /** @return list<array{slot: class-string, id: string, key: string, implementation: class-string}> */
    public function slotContributions(): array
    {
        return [[
            'slot' => OutboxConsumer::class,
            'id' => 'forum.flag-audit',
            'key' => 'chatom.forum.flag-audit',
            'implementation' => ForumFlagAuditConsumer::class,
        ]];
    }

    public function tablePrefix(): string
    {
        return 'chatom_forum';
    }

    /** @return list<string> */
    public function tableNouns(): array
    {
        return [
            'categories',
            'tags',
            'tag_groups',
            'tag_group_members',
            'topics',
            'topic_tags',
            'category_tag_rules',
            'message_votes',
            'message_vote_stats',
            'topic_user_state',
            'subscriptions',
            'flags',
            'moderation',
            'member_trust',
            'search_document',
            'search_projection_state',
        ];
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [ForumSchemaSets::class];
    }

    /** @return list<class-string> */
    public function schemaComponents(): array
    {
        return [ForumSchemaComponent::class];
    }

    /** @return list<class-string> */
    public function panelProviders(): array
    {
        return [ForumPanelProvider::class];
    }

    /** @return list<class-string> */
    public function healthChecks(): array
    {
        return [ForumDoctorCheck::class];
    }

    /** @return list<class-string> */
    public function problemProviders(): array
    {
        return [ForumProblemDefinitions::class];
    }

    /**
     * The `message.send` / `message.edit` / `message.delete` stages of forum topics.
     *
     * @return list<StageDefinition>
     */
    public static function stages(): array
    {
        return ForumContributions::messageStages();
    }

    /**
     * The threaded, moderated topic: threads on, reactions on, a slow-mode floor to curb floods, and
     * a moderation-leaning grant matrix where only owners and moderators delete any message or lock the channel
     * (UpdateChannel). The host may still override it under `chatom.channel_types.forum_topic`.
     */
    public static function channelType(): ChannelTypeDefinition
    {
        return ForumFoundationContribution::channelType();
    }
}
