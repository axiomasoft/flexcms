<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Plugin;

use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingStoreRepository;
use Chatom\Forum\Search\Internal\Persistence\ForumSearchStoreRepository;
use Chatom\Messages\Contracts\MessagePurgeMember;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Internal;

/** Cleans up Forum-owned search projections, read pointers, and ranking state inside the core purge transaction. */
#[Internal]
final readonly class ForumPurgeMember implements MessagePurgeMember
{
    public function __construct(
        private ForumSettings $settings,
        private ForumSearchStoreRepository $search,
        private ForumRankingStoreRepository $ranking,
        private SpaceTransactions $transactions,
        private SpaceDefinitions $spaces,
    ) {}

    public function blocksPurge(SpaceId $space, MessageId $message): bool
    {
        return false;
    }

    public function purge(SpaceId $space, MessageSnapshot $message): void
    {
        if ($space->value !== $this->settings->space) {
            return;
        }

        $connection = $this->transactions->connection($space);
        $resolved = $this->spaces->get($space);
        $schema = $connection->getSchemaBuilder();

        if ($schema->hasTable($resolved->table('search_document'))) {
            $this->search->delete($message->id->value);
        }

        $readStateTable = $resolved->table('topic_user_state');
        if ($schema->hasTable($readStateTable)) {
            $connection->table($readStateTable)
                ->where('last_seen_message_id', $message->id->value)
                ->update(['last_seen_message_id' => null]);
        }

        $topicsTable = $resolved->table('topics');
        if ($schema->hasTable($topicsTable)) {
            $affected = $connection->table($topicsTable)
                ->where('channel_id', $message->channel->value)
                ->where('accepted_message_id', $message->id->value)
                ->update(['accepted_message_id' => null, 'needs_rerank' => true]);

            if ($affected === 0) {
                $this->ranking->markDirtyByChannel($message->channel->value);
            }
        }
    }
}
