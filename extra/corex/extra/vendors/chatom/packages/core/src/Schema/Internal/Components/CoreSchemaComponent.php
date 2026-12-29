<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Components;

use Chatom\Schema\Contracts\RetiresSteps;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Internal\Steps\V1;
use Chatom\Schema\Internal\Steps\V2;
use Packman\Attributes\Internal;

/** Core tables of every space. The step list is append-only. */
#[Internal]
final class CoreSchemaComponent implements RetiresSteps, SchemaComponent
{
    /**
     * Append-only ownership reservations. Only implemented classes enter steps().
     *
     * @var array<string, string>
     */
    public const array DELIVERY_STEP_RESERVATIONS = [
        '2026_10_24_000001_create_outbox_deliveries' => 'P3.1: V1/CreateOutboxDeliveries.php',
        '2026_10_24_000010_create_agent_reply_slots' => 'P3.7: V1/CreateAgentReplySlots.php',
        '2026_10_24_000011_create_agent_reply_changes' => 'P3.7: V1/CreateAgentReplyChanges.php',
        '2026_10_24_000020_add_notification_join_position' => 'P3.9: V1/AddNotificationJoinPosition.php',
    ];

    public function id(): string
    {
        return 'core';
    }

    public function tables(): array
    {
        return ['space_state', 'channels', 'members', 'messages', 'reactions', 'pins', 'mentions', 'receipts', 'outbox', 'outbox_deliveries', 'agent_reply_slots', 'agent_reply_changes', 'message_hides'];
    }

    public function steps(): array
    {
        return [
            '2026_10_01_000001_create_space_state' => V1\CreateSpaceState::class,
            '2026_10_01_000002_create_channels' => V1\CreateChannels::class,
            '2026_10_01_000003_create_members' => V1\CreateMembers::class,
            '2026_10_01_000004_create_messages' => V1\CreateMessages::class,
            '2026_10_01_000005_create_reactions' => V1\CreateReactions::class,
            '2026_10_01_000006_create_pins' => V1\CreatePins::class,
            '2026_10_01_000007_create_mentions' => V1\CreateMentions::class,
            '2026_10_01_000008_create_receipts' => V1\CreateReceipts::class,
            '2026_10_01_000009_create_outbox' => V1\CreateOutbox::class,
            '2026_10_24_000001_create_outbox_deliveries' => V1\CreateOutboxDeliveries::class,
            '2026_10_24_000010_create_agent_reply_slots' => V1\CreateAgentReplySlots::class,
            '2026_10_24_000011_create_agent_reply_changes' => V1\CreateAgentReplyChanges::class,
            '2026_10_24_000020_add_notification_join_position' => V1\AddNotificationJoinPosition::class,
            '2026_11_14_000001_create_message_hides' => V2\CreateMessageHides::class,
            '2026_12_12_000001_add_high_scale_core_indexes' => V2\AddHighScaleCoreIndexes::class,
        ];
    }

    public function dependsOn(): array
    {
        return [];
    }

    public function appliesTo(SchemaSpace $space): bool
    {
        return true;
    }

    /** Pre-release step ids folded or renamed at the 1.0 schema freeze. */
    public function retiredSteps(): array
    {
        return ['2026_10_07_000001_drop_reply_count' => 'folded into 2026_10_01_000004_create_messages'];
    }
}
