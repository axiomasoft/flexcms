<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Persistence;

use Chatom\Forum\Moderation\Internal\Models\ForumModerationAction;
use Packman\Attributes\Internal;

/**
 * Read side of the append-only moderator audit store. Opens no transactions and
 * performs no mutations.
 *
 * Its one job for this slice is the restore target: the status a post held BEFORE its
 * most recent hide, read from the latest hide audit row's prev_status — so a restore
 * reverts to the ACTUAL prior visible value (not a hardcoded 'sent'), and a post hidden
 * from 'read' comes back 'read'.
 */
#[Internal]
final readonly class ForumModerationReadRepository
{
    /**
     * The prev_status recorded by the most recent HIDE on a post, or null when the post
     * has no hide on record (nothing to restore to). Read from the append-only audit,
     * newest hide first.
     */
    public function lastHidePrevStatus(string $messageId): ?string
    {
        $row = ForumModerationAction::query()
            ->forMessage($messageId)
            ->where('action', ForumModerationAction::ACTION_HIDE)
            ->orderByDesc((new ForumModerationAction)->getKeyName())
            ->first();

        $prev = $row?->getAttribute('prev_status');

        return is_string($prev) ? $prev : null;
    }
}
