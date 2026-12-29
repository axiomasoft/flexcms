<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Enums;

use Packman\Attributes\Internal;

/**
 * The watch level of a forum subscription (plan §notif). Levels are an escalating
 * scale of how much a subscriber wants to hear about a target:
 *
 *   muted    → suppress everything, INCLUDING the unread indicator on the topic list
 *   normal   → the default: participate/notified on direct mentions/replies only
 *   tracking → surface unread/new-since but no push notification
 *   watching → notify on every new post (delivery is a LATER slice)
 *
 * This slice persists the level and honours `muted` on the read-path unread indicator;
 * notification DELIVERY (fan-out, digests, push) is DEFERRED to the notifications slice.
 */
#[Internal]
enum ForumSubscriptionLevel: string
{
    case Muted = 'muted';
    case Normal = 'normal';
    case Tracking = 'tracking';
    case Watching = 'watching';

    /**
     * The level for a request value, or null when absent/unknown — the caller decides
     * whether an unknown level is a validation error or a fallback to the default.
     */
    public static function fromRequest(?string $value): ?self
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::tryFrom($value);
    }
}
