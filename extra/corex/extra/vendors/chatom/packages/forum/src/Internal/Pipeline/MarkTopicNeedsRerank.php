<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline;

use Chatom\Authorization\Data\LockedChannel;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingStoreRepository;
use Chatom\Forum\Ranking\Internal\Services\RecomputeTopicScoresService;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Pipeline\PersistedMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\SpaceTransactions;
use LogicException;
use Packman\Attributes\Internal;
use Throwable;

/** Dirty marks are synchronous; failed delete privacy rescoring leaves recoverable work. */
#[Internal]
final readonly class MarkTopicNeedsRerank implements Stage
{
    public function __construct(
        private ForumRankingStoreRepository $ranking,
        private RecomputeTopicScoresService $scores,
        private ForumSettings $settings,
        private ForumTopicReadRepository $topics,
        private SpaceTransactions $transactions,
        private MessageReadLocks $readLocks,
    ) {}

    public function handle(OperationContext $context): void
    {
        if ($context->space()->value !== $this->settings->space) {
            return;
        }

        if ($context->operation() === 'message.send' && $context->phase() === Phase::Project) {
            $this->ranking->markDirtyByChannel($context->get(PersistedMessage::class)->message->channel->value);

            return;
        }

        if ($context->operation() === 'message.delete' && $context->phase() === Phase::Project) {
            $channel = $context->get(LockedChannel::class);
            $this->ranking->markDirtyByChannel($channel->snapshot->id->value);

            try {
                $this->transactions->run($context->space(), function () use ($context, $channel): void {
                    $scope = $this->readLocks->fromOperation($context, [$channel]);
                    $this->scores->recompute($this->topics->lockOfChannel($channel->snapshot->id->value), $scope);
                });
            } catch (Throwable $error) {
                // Preserve delete's privacy rescore and its durable dirty marker on failure.
                report($error);
            }

            return;
        }

        // Retain the existing contributed stage ID. The polling reranker owns recovery.
        if ($context->operation() === 'message.delete' && $context->phase() === Phase::AfterCommit) {
            return;
        }

        throw new LogicException('Unsupported Forum ranking stage.');
    }
}
