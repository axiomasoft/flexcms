<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema;

use Chatom\Forum\Internal\Schema\Steps\V1;
use Chatom\Forum\Internal\Schema\Steps\V2\AddHighScaleForumIndexes;
use Chatom\Forum\Internal\Schema\Steps\V2\AddReadPosition;
use Chatom\Forum\Search\Internal\Schema\V1\CreateSearchProjectionState;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Packman\Attributes\Internal;

/**
 * Forum tables exist only in the forum space (chatom-forum.space). Logical names carry no `forum_` prefix: the forum
 * space's own table prefix (default `chatom_{space}`) already scopes them — `chatom_forum_topics`.
 */
#[Internal]
final readonly class ForumSchemaComponent implements SchemaComponent
{
    public function __construct(private string $forumSpace) {}

    public function id(): string
    {
        return 'forum';
    }

    public function tables(): array
    {
        return [
            'categories', 'tags', 'tag_groups', 'tag_group_members', 'topics', 'topic_tags', 'category_tag_rules',
            'message_votes', 'message_vote_stats', 'topic_user_state', 'subscriptions', 'flags', 'moderation',
            'member_trust', 'search_document', 'search_projection_state',
        ];
    }

    public function steps(): array
    {
        return [
            '2026_10_01_000401_create_categories' => V1\CreateCategories::class,
            '2026_10_01_000402_create_tags' => V1\CreateTags::class,
            '2026_10_01_000403_create_tag_groups' => V1\CreateTagGroups::class,
            '2026_10_01_000404_create_tag_group_members' => V1\CreateTagGroupMembers::class,
            '2026_10_01_000405_create_topics' => V1\CreateTopics::class,
            '2026_10_01_000406_create_topic_tags' => V1\CreateTopicTags::class,
            '2026_10_01_000407_create_category_tag_rules' => V1\CreateCategoryTagRules::class,
            '2026_10_01_000408_create_message_votes' => V1\CreateMessageVotes::class,
            '2026_10_01_000409_create_message_vote_stats' => V1\CreateMessageVoteStats::class,
            '2026_10_01_000410_create_topic_user_state' => V1\CreateTopicUserState::class,
            '2026_10_01_000411_create_subscriptions' => V1\CreateSubscriptions::class,
            '2026_10_01_000412_create_flags' => V1\CreateFlags::class,
            '2026_10_01_000413_create_moderation' => V1\CreateModeration::class,
            '2026_10_01_000414_create_member_trust' => V1\CreateMemberTrust::class,
            '2026_10_01_000415_create_search_document' => V1\CreateSearchDocument::class,
            '2026_10_27_000416_create_search_projection_state' => CreateSearchProjectionState::class,
            '2026_11_14_000417_add_read_position' => AddReadPosition::class,
            '2026_12_12_000418_add_high_scale_forum_indexes' => AddHighScaleForumIndexes::class,
        ];
    }

    public function dependsOn(): array
    {
        return ['core'];
    }

    public function appliesTo(SchemaSpace $space): bool
    {
        return $space->id === $this->forumSpace;
    }
}
