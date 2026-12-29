<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Services;

use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\KeyShape;
use Chatom\Support\Internal\Values;
use Chatom\Telemetry\Enums\ProjectionCode;
use Illuminate\Support\Facades\DB;
use Packman\Attributes\Internal;

/**
 * PRJ-REACTION: regroup reaction rows by emoji onto messages.reaction_summary.
 */
#[Internal]
final readonly class ReactionRebuilder implements ProjectionRebuilder
{
    public function __construct(private SpaceTransactions $transactions) {}

    public function projection(): ProjectionCode
    {
        return ProjectionCode::Reaction;
    }

    public function rebuildable(): bool
    {
        return true;
    }

    public function catchUp(): bool
    {
        return true;
    }

    public function inspect(Space $space, RepairScope $scope): RepairManifest
    {
        $ids = $scope->remainingIds();
        $connection = $this->transactions->connection($space->spaceId());
        $messages = $space->table('messages');
        $drifted = 0;

        foreach ($ids as $id) {
            $stored = $connection->table($messages)->where('id', KeyShape::bind($space->idStrategyKey(), $id))->value('reaction_summary');
            $expected = $this->summary($space, $id);
            $storedList = $this->decode($stored);

            if (($storedList <=> $expected) !== 0) {
                $drifted++;
            }
        }

        return new RepairManifest(
            projection: ProjectionCode::Reaction,
            spaceId: $space->getId(),
            ids: $ids,
            count: count($ids),
            drifted: $drifted,
            digest: RepairManifest::digestForScope($scope),
            outcome: RepairOutcome::DryRun,
        );
    }

    public function applyOne(Space $space, string $id): void
    {
        $connection = $this->transactions->connection($space->spaceId());
        $messages = $space->table('messages');
        $id = KeyShape::bind($space->idStrategyKey(), $id);
        $locked = $connection->table($messages)->where('id', $id)->lockForUpdate()->first();

        if ($locked === null) {
            throw RepairRefusedException::forMessage('unknown_id');
        }

        $summary = $this->summary($space, (string) $id);

        $connection->table($messages)->where('id', $id)->update([
            'reaction_summary' => $summary === [] ? null : json_encode($summary, JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function summary(Space $space, string $messageId): array
    {
        $reactions = $space->table('reactions');

        return Values::integers($this->transactions->connection($space->spaceId())
            ->table($reactions)
            ->where('message_id', KeyShape::bind($space->idStrategyKey(), $messageId))
            ->select('emoji', DB::raw('count(*) as aggregate'))
            ->groupBy('emoji')
            ->pluck('aggregate', 'emoji')
            ->all());
    }

    /**
     * @return array<array-key, int>|null null means malformed, including a lossy count.
     */
    private function decode(mixed $stored): ?array
    {
        if ($stored === null || $stored === '') {
            return [];
        }

        $decoded = is_string($stored) ? json_decode($stored, true) : $stored;

        if (! is_array($decoded)) {
            return null;
        }
        $counts = [];
        foreach ($decoded as $emoji => $count) {
            if (is_int($count) && $count >= 0) {
                $counts[$emoji] = $count;
            } elseif (is_string($count) && preg_match('/\A(?:0|[1-9][0-9]*)\z/', $count) === 1
                && ($integer = filter_var($count, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]])) !== false) {
                $counts[$emoji] = $integer;
            } else {
                return null;
            }
        }

        return $counts;
    }
}
