<?php

declare(strict_types=1);

namespace Chatom\Forum;

use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMention;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Internal\Models\ForumReaction;
use Chatom\Forum\Internal\Services\ForumCompanionContext;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * The forum's OWN chatom space (per-space opt-in). The forum is a distinct,
 * long-lived domain, so its conversational state lives in isolated forum_* tables
 * rather than the shared default-space chatom_* schema — keeping forum channels,
 * posts, members and the per-message reactions/mentions fully
 * separate from the default chat messenger.
 *
 * The space declares EXPLICIT maps rather than a bare prefix:
 *  - an explicit table map (forum_channels/members/messages + the per-space core
 *    reactions/mentions tables, all forum_*), so the physical names
 *    are git-visible and the side-table migrations can target them when creating the schema;
 *  - a CONCRETE model map  of thin per-space models under Internal/Models/ —
 *    NOT runtime-$table — so the core repositories rehydrate forum rows to the
 *    right table across jobs, broadcasts and Scout.
 *
 * Files are not the forum's: it declares no attachment model and no `attachments` feature. A host adds
 * them through `chatom-forum.models` / `chatom-forum.features` with a model scaffolded by
 * `chatom:make-space <space> --entities-only`.
 *
 * The id strategy is uuid7 (the global default, matching the channels key type the
 * forum side-tables share). The channel type stays the forum's `forum_topic`.
 *
 * The space name is read from config('chatom-forum.space') — the SINGLE source the provider,
 * the per-space models and the side-table migrations all share — so a host app may
 * rename it to any DEDICATED name before the SpaceDefinitions is built. It must NOT be
 * 'default': the forum requires its own space, and sharing the default messenger space
 * is unsupported in v1 (rejected fail-fast below), not a silent UnknownSpaceException.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
class ForumSpaceProvider extends ChatSpaceProvider
{
    /** Optional forum features backed by an entity the forum does not declare: feature => model key. */
    private const array FEATURE_MODELS = ['attachments' => 'attachment', 'pins' => 'pin'];

    public function space(Space $space): Space
    {
        $settings = $this->settings()->get(ForumSettings::class);
        $name = $settings->space;

        $forum = $space
            ->id($name)
            ->channelType($settings->channelType)
            ->channelTypes([$settings->channelType])
            ->idStrategy($this->settings()->get(IdStrategySettings::class)->default->value)
            ->tablePrefix("chatom_{$name}")
            ->models([
                'channel' => ForumChannel::class,
                'member' => ForumMember::class,
                'message' => ForumMessage::class,
                'reaction' => ForumReaction::class,
                'mention' => ForumMention::class,
                ...$settings->models,
            ])
            ->features([
                'reactions' => true,
                'threads' => true,
                // Pins are NOT a forum facet — drop the table so the builder does
                // not fall back to the shared default chatom_pins (no map entry).
                'pins' => false,
                // The attachments capability is on by default in every space; the forum has no file model of
                // its own, so files stay off until the host binds one and switches them on.
                'attachments' => false,
                ...$settings->features,
            ]);

        $connection = $settings->connection;

        if (is_string($connection) && $connection !== '') {
            $forum->connection($connection);
        }

        return $forum;
    }

    /**
     * The forum is one closed context per connection: a second space that claims the forum topic table on the
     * same connection is a compile error (FORUM_MULTIPLE_CONTEXTS), not a boot-time surprise.
     */
    public function validate(array $spaces): void
    {
        $settings = $this->settings()->get(ForumSettings::class);

        (new ForumCompanionContext)->assertCompiled($spaces, $settings->space);

        // A feature whose entity has no model of the forum's own would write to the default space's tables.
        foreach (self::FEATURE_MODELS as $feature => $entity) {
            if (($settings->features[$feature] ?? false) && ! isset($settings->models[$entity])) {
                $code = $feature === 'attachments' ? 'CAP-ATT-001: ' : '';

                throw InvalidConfigurationException::forMessage(
                    "{$code}forum space [{$settings->space}] enables {$feature} but chatom-forum.models has no [{$entity}] model; scaffold one with chatom:make-space {$settings->space} --entities-only.",
                );
            }
        }
    }
}
