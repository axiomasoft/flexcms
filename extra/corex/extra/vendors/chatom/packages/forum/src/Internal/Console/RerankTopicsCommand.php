<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Console;

use Chatom\Forum\Internal\Services\ForumCompanionContext;
use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingReadRepository;
use Chatom\Forum\Ranking\Internal\Services\RecomputeTopicScoresService;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Packman\Attributes\Internal;

/**
 * Sweep bounded, nonlocking candidates. Each transaction acquires canonical channel locks,
 * then current topic locks/rechecks, then current stream/stat aggregates and score writes.
 * Duplicate candidates are safe: a later worker rechecks after waiting. Rows dirtied behind
 * this sweep's keyset remain available for the next invocation; a sweep is not a queue claim.
 */
#[Internal]
final class RerankTopicsCommand extends Command
{
    protected $signature = 'chatom:forum:rerank {--chunk=200 : Topics rescored per locked transaction}';

    protected $description = 'Recompute hot/top scores for dirty (and activity-changed) forum topics — the ranking source of truth';

    public function handle(
        ForumRankingReadRepository $reads,
        RecomputeTopicScoresService $recompute,
        ForumCompanionContext $context,
        MessageReadLocks $locks,
    ): int {
        $chunk = $this->chunkSize();
        $total = 0;
        $after = null;

        while (true) {
            $result = resolve(SpaceTransactions::class)->run(SpaceId::from(($context->space())->getId()), function () use ($reads, $recompute, $chunk, $locks, $context, $after): array {
                $candidates = $reads->candidateChannels($chunk, $after);

                if ($candidates === []) {
                    return [0, null];
                }
                $scope = $locks->forMaintenanceTransaction(SpaceId::from($context->space()->getId()), $candidates);
                /** @var Collection<int, ForumTopic> $topics */
                $topics = $reads->lockDirtyChunk($scope);

                return [$recompute->recompute(topics: $topics, scope: $scope, scoredAt: Date::now()), end($candidates)->value];
            });

            if ($result[1] === null) {
                break;
            }

            $total += $result[0];
            $after = $result[1];
        }

        $this->components->info("Reranked {$total} forum topic(s).");

        return self::SUCCESS;
    }

    /**
     * The per-transaction chunk size, floored at 1 so a bad --chunk cannot stall the
     * loop with a zero-row claim.
     */
    private function chunkSize(): int
    {
        $chunk = $this->option('chunk');

        if (is_numeric($chunk) && (int) $chunk >= 1) {
            return (int) $chunk;
        }

        return 200;
    }
}
