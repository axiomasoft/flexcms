<?php

declare(strict_types=1);

namespace Chatom\Forum\ReadState\Internal\Http\Resources;

use Packman\Attributes\Internal;

/**
 * Builds the per-viewer unread indicator merged onto a topic resource's `viewer_state`
 * on the topic LIST — mirroring how MessageResource carries viewer_state and how
 * ForumPostVote rides on a post. Pure shaping (no queries): the watermarks, latest post
 * ordinals and muted set are BATCH-loaded once by the controller (one query each across
 * the whole page, no per-topic N+1) and looked up per topic here.
 *
 * The indicator is DERIVED from the viewer's forward-only watermark vs the topic's
 * latest post ordinal:
 *   - latest <= watermark              → fully read → NO block (sparse: viewer_state
 *                                        stays null when there is nothing unread)
 *   - watermark == 0 (never opened)    → status 'new-since' (the whole topic is new)
 *   - 0 < watermark < latest           → status 'unread' (new posts since read-state)
 *   - a MUTED topic subscription       → suppress the indicator entirely (NO block),
 *                                        regardless of unread count
 *
 * The block is deliberately absent (not a zero-filled object) when there is nothing to
 * show, so viewer_state is sparse and correct per DISTINCT viewer — a viewer with no
 * unread contributes no state, exactly like the vote viewer_state.
 */
#[Internal]
final class ForumTopicViewerState
{
    /**
     * The viewer_state block for one topic, or null when there is nothing unread / the
     * topic is muted. When present: { read: { status, last_seen_post_number,
     * latest_post_number, unread_count } }.
     *
     * @param  array<string, int>  $watermarks  channel id => last_seen_post_number
     * @param  array<string, int>  $latestPostNumbers  channel id => visible post count
     * @param  array<string, bool>  $mutedChannelIds  channel id => true (muted topics)
     * @param  array<string, int>|null  $unreadCounts  channel id => durable-frontier unread count
     * @return array<string, mixed>|null
     */
    public static function forTopic(
        string $channelId,
        array $watermarks,
        array $latestPostNumbers,
        array $mutedChannelIds,
        ?array $unreadCounts = null,
    ): ?array {
        // A muted topic never shows an unread indicator, regardless of unread count.
        if (($mutedChannelIds[$channelId] ?? false) === true) {
            return null;
        }

        $latest = $latestPostNumbers[$channelId] ?? 0;
        $watermark = $watermarks[$channelId] ?? 0;
        $unread = $unreadCounts[$channelId] ?? max(0, $latest - $watermark);

        // Nothing unread (fully read, or an empty topic) → sparse: no block.
        if ($unread === 0) {
            return null;
        }

        $status = $watermark === 0 ? 'new-since' : 'unread';

        return [
            'read' => [
                'status' => $status,
                'last_seen_post_number' => $watermark,
                'latest_post_number' => $latest,
                'unread_count' => $unread,
            ],
        ];
    }
}
