<?php

declare(strict_types=1);

namespace Chatom\Forum\ReadState\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\ReadState\Internal\Models\ForumTopicUserState;
use Chatom\Messages\Data\MessageStreamCursor;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * Write side of the forum read-state store: the FORWARD-ONLY, race-safe advance of a
 * viewer's topic watermark. Opens no transactions and dispatches no events — it runs
 * inside PersistMarkRead's transaction and that stage owns the lifecycle.
 *
 * The forward-only rule (a watermark never moves backwards, only the max is kept) is
 * the DATABASE's job, not a read-then-write in PHP that would race. Two statements:
 *
 *   1. an UPSERT keyed on the composite PK (member_id, channel_id) that INSERTS the row
 *      when absent and, on collision, only STAMPS last_read_at + notification bookkeeping
 *      — it does NOT set last_seen_post_number, so a concurrent duplicate can never
 *      clobber a higher watermark through this path;
 *   2. a conditional UPDATE that raises last_seen_post_number to $postNumber ONLY
 *      WHERE the stored value is strictly lower — the comparison is atomic in the DB,
 *      so two concurrent reads that both computed a stale lower value cannot regress the
 *      watermark, and the higher of two concurrent advances wins.
 *
 * There is deliberately NO read-then-write of the current watermark in PHP.
 */
#[Internal]
final readonly class ForumReadStateStoreRepository
{
    /**
     * Advance the viewer's watermark on a topic to at least $postNumber, FORWARD-ONLY
     * and race-safe. Stamps last_read_at on every read (the row always exists after the
     * upsert). Returns the resulting row (re-read so the caller sees the effective,
     * possibly-higher, watermark).
     */
    public function advanceWatermark(
        ActorRef $memberId,
        string $channelId,
        int $postNumber,
        Carbon $readAt,
        ?MessageStreamCursor $cursor = null,
    ): ForumTopicUserState {
        // 1. Ensure the row exists and stamp the read time. On PK collision we
        // intentionally update ONLY last_read_at/updated_at — never last_seen_post_number
        // — so this path cannot lower a higher existing watermark.
        ForumTopicUserState::query()->upsert(
            values: [
                [
                    'member_type' => $memberId->type, 'member_id' => $memberId->id,
                    'channel_id' => $channelId,
                    'last_seen_post_number' => max($postNumber, 0),
                    'last_seen_message_id' => $cursor?->message->value,
                    'last_seen_created_at' => $cursor?->createdAt,
                    'last_read_at' => $readAt,
                    'notification_level' => 'normal',
                    'created_at' => $readAt,
                    'updated_at' => $readAt,
                ],
            ],
            uniqueBy: ['member_type', 'member_id', 'channel_id'],
            update: ['last_read_at', 'updated_at'],
        );

        // 2. Raise the watermark FORWARD-ONLY: the atomic WHERE guard keeps the max
        // under concurrency (a stale lower value never regresses a higher stored one).
        ForumTopicUserState::query()
            ->forWatermark($memberId, $channelId)
            ->where('last_seen_post_number', '<', $postNumber)
            ->update([
                'last_seen_post_number' => $postNumber,
                'updated_at' => $readAt,
            ]);

        if ($cursor instanceof MessageStreamCursor) {
            ForumTopicUserState::query()->forWatermark($memberId, $channelId)
                ->where(fn ($query) => $query->whereNull('last_seen_created_at')
                    ->orWhere('last_seen_created_at', '<', $cursor->createdAt)
                    ->orWhere(fn ($tie) => $tie->where('last_seen_created_at', $cursor->createdAt)->where('last_seen_message_id', '<', $cursor->message->value)))
                ->update(['last_seen_message_id' => $cursor->message->value, 'last_seen_created_at' => $cursor->createdAt]);
        }

        /** @var ForumTopicUserState $state */
        $state = ForumTopicUserState::query()
            ->forWatermark($memberId, $channelId)
            ->first();

        return $state;
    }
}
