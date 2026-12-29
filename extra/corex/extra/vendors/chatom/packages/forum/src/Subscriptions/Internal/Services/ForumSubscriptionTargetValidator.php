<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Taxonomy\Internal\Persistence\ForumCategoryReadRepository;
use Chatom\Forum\Taxonomy\Internal\Persistence\ForumTagReadRepository;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Internal;
use TypeError;

/**
 * Read-only evaluator that validates a subscription TARGET before the row is written:
 * the target must EXIST, and — for a topic — the subscriber must be a MEMBER of the
 * topic channel (you cannot watch a topic you may not see). Category/tag existence is
 * checked against the taxonomy; their VIEW-ACL is category-first and enforced on the
 * read path, so a subscription row for a category/tag is harmless without a membership
 * check here (a later slice may narrow this once category ACLs are wired).
 *
 * No persistence, no Request — a pure evaluator (canon: *Service read-only). It only
 * throws ValidationException (422) on an unknown target and NotAMember on a
 * non-member topic — the Authorize stage calls it before the upsert.
 */
#[Internal]
final readonly class ForumSubscriptionTargetValidator
{
    public function __construct(
        private ForumTopicReadRepository $topics,
        private ForumCategoryReadRepository $categories,
        private ForumTagReadRepository $tags,
        private ForumActorGuard $guard,
        private ChannelSnapshotReader $channels,
    ) {}

    /**
     * Assert the (type, id) target exists — and, for a topic, that $subscriber is a
     * member of its channel. A topic target_id is the topic's CHANNEL id. $locked (Reauthorize) checks the locked
     * target row, and for a topic the locked channel and seat.
     *
     * @throws ValidationException
     */
    public function assertValid(
        Actor $subscriber,
        ForumSubscriptionTarget $targetType,
        string $targetId,
        ?string $space,
        ?OperationContext $context = null,
    ): void {
        match ($targetType) {
            ForumSubscriptionTarget::Topic => $this->assertTopic(subscriber: $subscriber, channelId: $targetId, space: $space, context: $context),
            ForumSubscriptionTarget::Category => $this->assertExists(exists: $this->row($this->categories->findById($targetId), $context instanceof OperationContext && $this->guard->locked($context)) instanceof ForumCategory),
            ForumSubscriptionTarget::Tag => $this->assertExists(exists: $this->row($this->tags->findById($targetId), $context instanceof OperationContext && $this->guard->locked($context)) instanceof ForumTag),
        };
    }

    /** Lock only Forum-owned taxonomy rows. */
    private function row(ForumCategory|ForumTag|null $row, bool $locked): ForumCategory|ForumTag|null
    {
        if ($row === null || ! $locked) {
            return $row;
        }

        return $row instanceof ForumCategory
            ? ForumCategory::query()->whereKey($row->getKey())->lockForUpdate()->first()
            : ForumTag::query()->whereKey($row->getKey())->lockForUpdate()->first();
    }

    /**
     * A topic target must resolve to an existing topic whose channel the subscriber may view: a member of a channel
     * that is not deleted, which the space's channel policy shows it — you cannot watch a topic you may not open. Every
     * failure answers with the same 422, so the response does not tell a private topic exists.
     *
     * @throws ValidationException
     */
    private function assertTopic(Actor $subscriber, string $channelId, ?string $space, ?OperationContext $context): void
    {
        $topic = $this->topics->findByChannelId($channelId);

        $this->assertExists(exists: $topic instanceof ForumTopic);

        $locked = $context instanceof OperationContext && $this->guard->locked($context);
        $channel = $locked ? $context->get(LockedChannel::class)->snapshot
            : $this->channels->find(SpaceId::from($space ?? throw new TypeError('A topic subscription requires a space.')), ChannelId::from($channelId));

        try {
            $visible = $channel instanceof ChannelSnapshot && $this->guard->allows($channel, $subscriber, null, false, $context);
        } catch (ActionNotAllowedException) {
            $visible = false;
        }

        // A topic the subscriber cannot see answers like a missing one: the same 422 body, no existence oracle.
        $this->assertExists(exists: $visible);
    }

    /**
     * @throws ValidationException
     */
    private function assertExists(bool $exists): void
    {
        if (! $exists) {
            throw ValidationException::withMessages([
                'target_id' => ['The subscription target does not exist.'],
            ]);
        }
    }
}
