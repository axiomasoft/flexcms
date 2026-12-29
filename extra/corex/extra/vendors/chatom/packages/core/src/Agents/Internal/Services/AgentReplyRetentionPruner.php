<?php

declare(strict_types=1);

namespace Chatom\Agents\Internal\Services;

use Carbon\CarbonInterface;
use Chatom\Agents\Contracts\AgentReplyPruner;
use Chatom\Agents\Data\AgentReplyPruneResult;
use Chatom\Outbox\Internal\DeliveryStorage;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use Packman\Attributes\Internal;

#[Internal]
final readonly class AgentReplyRetentionPruner implements AgentReplyPruner
{
    public function __construct(
        private SpaceDefinitions $spaces,
        private SpaceTransactions $transactions,
    ) {}

    public function prune(CarbonInterface $cutoff, int $batchSize = 500): AgentReplyPruneResult
    {
        if ($batchSize < 1) {
            throw new InvalidArgumentException('Agent reply prune batch size must be at least 1.');
        }

        $slotsDeleted = 0;
        $changesDeleted = 0;
        $visited = [];

        foreach ($this->spaces->all() as $space) {
            $owner = DeliveryStorage::owner($this->spaces, $space->spaceId());
            $slotsTable = $owner->table('agent_reply_slots');
            $changesTable = $owner->table('agent_reply_changes');
            $storageKey = $space->connectionName().':'.$slotsTable.':'.$changesTable;

            if (isset($visited[$storageKey])) {
                continue;
            }
            $visited[$storageKey] = true;

            $connection = $this->transactions->connection($space->spaceId());
            $schema = $connection->getSchemaBuilder();

            if (! $schema->hasTable($slotsTable)) {
                continue;
            }

            $hasChanges = $schema->hasTable($changesTable);

            if ($hasChanges) {
                while (true) {
                    $changeBatch = $this->transactions->run($space->spaceId(), function () use ($connection, $changesTable, $cutoff, $batchSize): array {
                        $changeIds = $connection->table($changesTable)
                            ->where('updated_at', '<', $cutoff)
                            ->orderBy('id')
                            ->limit($batchSize)
                            ->lockForUpdate()
                            ->pluck('id')
                            ->all();

                        if ($changeIds === []) {
                            return ['picked' => 0, 'changes' => 0];
                        }

                        $deleted = $connection->table($changesTable)
                            ->whereIn('id', $changeIds)
                            ->where('updated_at', '<', $cutoff)
                            ->delete();

                        return ['picked' => count($changeIds), 'changes' => $deleted];
                    });

                    $changesDeleted += $changeBatch['changes'];

                    if ($changeBatch['picked'] < $batchSize) {
                        break;
                    }
                }
            }

            while (true) {
                $batch = $this->transactions->run($space->spaceId(), function () use ($connection, $slotsTable, $changesTable, $hasChanges, $cutoff, $batchSize): array {
                    $query = $connection->table($slotsTable)
                        ->where('updated_at', '<', $cutoff);

                    if ($hasChanges) {
                        $query->whereNotExists(function (Builder $sub) use ($changesTable, $slotsTable, $cutoff): void {
                            $sub->selectRaw('1')
                                ->from($changesTable)
                                ->whereColumn($changesTable.'.slot_id', $slotsTable.'.id')
                                ->where($changesTable.'.updated_at', '>=', $cutoff);
                        });
                    }

                    $slotIds = $query
                        ->orderBy('id')
                        ->limit($batchSize)
                        ->lockForUpdate()
                        ->pluck('id')
                        ->all();

                    if ($slotIds === []) {
                        return ['count' => 0, 'slots' => 0, 'changes' => 0];
                    }

                    $pickedCount = count($slotIds);
                    $changes = 0;

                    if ($hasChanges) {
                        $expiredChangeIds = $connection->table($changesTable)
                            ->whereIn('slot_id', $slotIds)
                            ->where('updated_at', '<', $cutoff)
                            ->lockForUpdate()
                            ->pluck('id')
                            ->all();

                        if ($expiredChangeIds !== []) {
                            $changes = $connection->table($changesTable)
                                ->whereIn('id', $expiredChangeIds)
                                ->where('updated_at', '<', $cutoff)
                                ->delete();
                        }

                        $blockedSlotIds = $connection->table($changesTable)
                            ->whereIn('slot_id', $slotIds)
                            ->distinct()
                            ->pluck('slot_id')
                            ->all();

                        if ($blockedSlotIds !== []) {
                            $slotIds = array_values(array_filter(
                                $slotIds,
                                static fn (mixed $id): bool => ! in_array($id, $blockedSlotIds, true),
                            ));
                        }
                    }

                    $slots = $slotIds !== []
                        ? $connection->table($slotsTable)
                            ->whereIn('id', $slotIds)
                            ->where('updated_at', '<', $cutoff)
                            ->delete()
                        : 0;

                    return ['count' => $pickedCount, 'slots' => $slots, 'changes' => $changes];
                });

                $slotsDeleted += $batch['slots'];
                $changesDeleted += $batch['changes'];

                if ($batch['count'] < $batchSize) {
                    break;
                }
            }
        }

        return new AgentReplyPruneResult(slots: $slotsDeleted, changes: $changesDeleted);
    }
}
