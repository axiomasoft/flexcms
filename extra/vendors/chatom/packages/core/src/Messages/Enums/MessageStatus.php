<?php

declare(strict_types=1);

namespace Chatom\Messages\Enums;

use Packman\Attributes\Api;

/**
 * Server-acceptance status of a message.
 *
 * Flat string-backed enum (no state-machine dependency yet). Per-recipient
 * delivered/read is derived from member read cursors, not from this column.
 *
 * The default a newly persisted message takes is Sent (see PersistMessage); the
 * Pending and Hidden cases are MODERATION-gate values, additive and inert until a
 * moderation flow (e.g. axiomasoft/chatom-forum) sets them — Pending holds a message out of
 * the visible stream awaiting review, Hidden withdraws an already-visible one. No
 * existing case is renamed or removed, and send behaviour is unchanged: nothing
 * in core assigns Pending/Hidden, so the visible/sent default stands until an
 * extension opts in.
 */
#[Api(since: '1.0')]
enum MessageStatus: string
{
    case Sending = 'sending';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Read = 'read';
    case Pending = 'pending';
    case Hidden = 'hidden';

    /**
     * Whether this status withholds the message from the visible stream — the
     * moderation gate an extension reads to decide if a message is shown.
     */
    public function isHiddenFromStream(): bool
    {
        return match ($this) {
            self::Pending, self::Hidden => true,
            default => false,
        };
    }
}
