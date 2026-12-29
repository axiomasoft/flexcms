<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Pins\Internal\Data\PinTransitionContext;
use Chatom\Pins\Internal\Data\PinTransitionResult;
use Chatom\Pins\Models\Pin;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Packman\Attributes\Internal;

/**
 * Read/store access to channel pins, resolved space-aware: the concrete
 * model and physical table come from the space's model map. Opens no
 * transactions and dispatches no events — the PinService orchestrates.
 */
#[Internal]
interface PinRepository
{
    /**
     * Lock channel, membership, message and the pin key in order.
     */
    public function lockPinTransition(
        string $channelId,
        string $messageId,
        ActorRef $pinnedBy,
        ?string $space = null,
    ): PinTransitionContext;

    public function transitionPin(PinTransitionContext $context): PinTransitionResult;

    public function transitionUnpin(PinTransitionContext $context): PinTransitionResult;

    /**
     * Cursor-paginated pins of a channel, newest pin first, with each pin's message
     * eager-loaded (no N+1).
     *
     * @return CursorPaginator<int, Pin>
     */
    public function paginateForChannel(
        string $channelId,
        ?string $cursor = null,
        int $limit = 50,
        ?string $space = null,
        ?ActorRef $viewer = null,
    ): CursorPaginator;
}
