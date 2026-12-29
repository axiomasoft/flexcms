<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Models\Channel;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\Data\MessageMutationResult;
use Chatom\Operations\Internal\Data\MessageTransitionContext;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Packman\Attributes\Internal;

/**
 * Read/store access to messages, resolved space-aware: the concrete
 * model and physical table come from the space's model/table map, so the same
 * contract serves the shared default schema and any per-space schema. The
 * optional $space argument selects the space; null resolves the default space
 * through the central SpaceRegistry.
 *
 * This is the swap seam for extreme scale (a ScyllaDB store on the SaaS) — the
 * core never touches Eloquent for messages except through here.
 */
#[Internal]
interface MessageRepository
{
    /**
     * Persist a new message from already-validated attributes. status is set by
     * the pipeline ('sent' = accepted by server). Allocates the next channel
     * position under the channel lock. Implementations stay inside the
     * caller's transaction and dispatch no events.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes, ?string $space = null, ?Channel $lockedChannel = null): Message;

    /**
     * Look up a message by its key within a space, or null when absent.
     */
    public function find(string $id, ?string $space = null): ?Message;

    /**
     * Look up a message including a soft-deleted row, or null when it was purged.
     */
    public function findWithTrashed(string $id, ?string $space = null): ?Message;

    /**
     * The top-level message of a reply's thread, derived from the parent chain (stored thread roots are not trusted
     * within the walk budget; past it, the stored root of the last ancestor counts when it names a top-level message
     * of the same channel). Soft-deleted ancestors are followed. Null when the reply has no parent or the chain cannot
     * be derived: a purged or foreign-channel ancestor, a cycle, or a chain past the budget without such a root.
     */
    public function threadRootOf(Message $reply, ?string $space = null): ?string;

    /**
     * The message for a channel and client key, optionally limited to one sender.
     * A null sender keeps the previous channel-wide lookup. A soft-deleted row still
     * occupies the client key, so it is included.
     */
    public function findByClientMessageId(
        string $channelId,
        string $clientMessageId,
        ?string $space = null,
        ?ActorRef $senderId = null,
    ): ?Message;

    /**
     * Apply a partial update to a message and return it refreshed.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function update(Message $message, array $attributes): Message;

    /**
     * Soft-delete a message (scope handling lives in the caller).
     */
    public function softDelete(Message $message): void;

    /**
     * The message row as committed now, read under a lock (exclusive, or shared when the caller only needs the row to
     * hold still). A plain read answers from the transaction's snapshot (MySQL repeatable read) and misses a hide,
     * delete or purge committed since; null when the row is gone.
     */
    public function lockCurrent(Message $message, bool $shared = false): ?Message;

    /** Current message read after the caller has locked its channel and actor seat. */
    public function lockInChannel(string $channelId, string $messageId, string $space): ?Message;

    /**
     * Lock the channel and message rows for an intent-changing mutation.
     */
    public function lockMessageTransition(
        string $channelId,
        string $messageId,
        ?string $space = null,
        ?Channel $lockedChannel = null,
    ): MessageTransitionContext;

    /**
     * Apply a guarded update when the expected revision matches.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function transitionMessageUpdate(
        MessageTransitionContext $context,
        array $attributes,
        int $expectedRevision,
    ): MessageMutationResult;

    /** Soft-delete under the channel/message lock when the revision matches. */
    public function transitionMessageDelete(MessageTransitionContext $context, int $expectedRevision): MessageMutationResult;

    /**
     * Cursor-paginated channel history, newest first (cursor-only).
     *
     * @return CursorPaginator<int, Message>
     */
    public function getHistory(string $channelId, ?string $cursor = null, int $limit = 50, ?string $space = null, ?ActorRef $viewer = null): CursorPaginator;

    /**
     * The most recent non-deleted message in a channel, or null when empty. Used
     * by read receipts to resolve "mark everything read" without an explicit
     * upper bound.
     */
    public function latestInChannel(string $channelId, ?string $space = null): ?Message;

    /**
     * Count of unread messages for a reader: commit positions after the reader's
     * private mark, excluding the reader's own messages and silent messages.
     * A null mark counts from the start of the channel.
     */
    public function countUnread(
        string $channelId,
        ActorRef $readerId,
        ?int $afterPosition,
        ?string $space = null,
    ): int;
}
