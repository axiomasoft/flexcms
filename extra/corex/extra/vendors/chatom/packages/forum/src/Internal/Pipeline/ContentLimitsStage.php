<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Forum\Internal\Settings\ForumContentLimits;
use Chatom\Forum\Moderation\Internal\Services\ForumDocumentInventory;
use Chatom\Forum\Moderation\Internal\Services\ForumTrust;
use Chatom\Messages\Contracts\MessageContentData;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ContentLimitsStage implements Stage
{
    use GatesForumPosts;

    public function __construct(
        private ForumTrust $trust,
        private ForumDocumentInventory $inventory,
        private ForumContentLimits $limits,
        private ActorDirectory $actors,
    ) {}

    public function handle(OperationContext $context): void
    {
        if ($this->limits->maxLinks === null && $this->limits->maxMentions === null) {
            return;
        }

        $target = $this->resolveTarget($context);

        if ($target === null) {
            return;
        }

        [$actorRef, $document] = $target;

        if (! $this->trust->isAtLeast(memberId: $actorRef, threshold: $this->limits->belowTrustLevel)) {
            $this->enforce(document: $document);
        }
    }

    /**
     * Resolve the actor and document to inspect for a gated forum send or edit, or null when out of scope.
     *
     * @return array{0: ActorRef, 1: MessageDocument}|null
     */
    private function resolveTarget(OperationContext $context): ?array
    {
        $data = $context->command();

        if ($data instanceof MessagePipeData) {
            if (! $this->gatesThisSend($data)) {
                return null;
            }

            return [$this->actors->refOf($data->sender()), $this->documentOf($data)];
        }

        if ($data instanceof MessageContentData && $this->gatesThisEdit($context)) {
            $document = $data->content();

            if (! $document instanceof MessageDocument) {
                return null;
            }

            return [$context->actor(), $document];
        }

        return null;
    }

    /**
     * Reject the send when the document exceeds any configured cap. Each cap is null =
     * no cap (skipped); a set cap that is exceeded throws a 422 with a machine reason.
     */
    private function enforce(MessageDocument $document): void
    {
        $this->assertUnderCap(
            actual: $this->inventory->linkCount($document),
            cap: $this->limits->maxLinks,
            reason: RejectionCode::TooManyLinks,
        );

        $this->assertUnderCap(
            actual: $this->inventory->mentionCount($document),
            cap: $this->limits->maxMentions,
            reason: RejectionCode::TooManyMentions,
        );
    }

    /**
     * @throws MessageRejectedException when a set cap is exceeded
     */
    private function assertUnderCap(int $actual, ?int $cap, RejectionCode $reason): void
    {
        if ($cap === null) {
            return;
        }

        if ($actual > $cap) {
            throw new MessageRejectedException(
                reason: $reason,
                message: "This post exceeds the allowed limit ({$cap}) for a new member.",
            );
        }
    }
}
