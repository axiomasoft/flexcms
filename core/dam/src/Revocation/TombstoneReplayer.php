<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Revocation;

use FlexCMS\Dam\Data\ReplayReport;
use FlexCMS\Dam\Enums\AssetStatus;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

/**
 * Replays `med_tombstones` after PITR restore so revoked assets can never resurrect.
 */
final readonly class TombstoneReplayer
{
    public function __construct(
        private ConnectionInterface $connection,
        private ClockInterface $clock,
    ) {}

    /**
     * @param  list<array{
     *     id?: string,
     *     installationId: string,
     *     scopeType: string,
     *     scopeId: string,
     *     fileId: string,
     *     fileVersion?: int|null,
     *     reason: string,
     *     restoreEpoch: string,
     *     revokedBy?: string|null,
     *     revokedAt?: string|null,
     * }>  $externalTombstones
     */
    public function replayForEpoch(
        string $epoch,
        ?string $installationId = null,
        array $externalTombstones = [],
    ): ReplayReport {
        if (preg_match('/\A[0-9a-f]{64}\z/D', $epoch) !== 1) {
            throw new InvalidArgumentException('Restore epoch must be a 64-character lowercase hex string.');
        }

        $now = $this->clock->now();
        $imported = 0;
        $reRevoked = 0;
        $replayedFileIds = [];

        $this->connection->transaction(function () use (
            $epoch,
            $installationId,
            $externalTombstones,
            $now,
            &$imported,
            &$reRevoked,
            &$replayedFileIds,
        ): void {
            foreach ($externalTombstones as $entry) {
                if ($entry['restoreEpoch'] !== $epoch) {
                    continue;
                }
                if ($installationId !== null && $entry['installationId'] !== $installationId) {
                    continue;
                }
                $exists = $this->connection->table('med_tombstones')
                    ->where('installation_id', $entry['installationId'])
                    ->where('scope_type', $entry['scopeType'])
                    ->where('scope_id', $entry['scopeId'])
                    ->where('file_id', $entry['fileId'])
                    ->exists();
                if (! $exists) {
                    $this->connection->table('med_tombstones')->insert([
                        'id' => isset($entry['id']) && $entry['id'] !== '' ? $entry['id'] : (string) Str::uuid7(),
                        'installation_id' => $entry['installationId'],
                        'scope_type' => $entry['scopeType'],
                        'scope_id' => $entry['scopeId'],
                        'file_id' => $entry['fileId'],
                        'file_version' => $entry['fileVersion'] ?? null,
                        'reason' => substr($entry['reason'], 0, 64),
                        'restore_epoch' => $entry['restoreEpoch'],
                        'revoked_by' => $entry['revokedBy'] ?? null,
                        'revoked_at' => $entry['revokedAt'] ?? $now,
                        'replayed_at' => null,
                    ]);
                    $imported++;
                }
            }

            $query = $this->connection->table('med_tombstones')
                ->where('restore_epoch', $epoch)
                ->orderBy('revoked_at');

            if ($installationId !== null) {
                $query->where('installation_id', $installationId);
            }

            $tombstones = $query->get();
            foreach ($tombstones as $tombstone) {
                $instId = is_string($tombstone->installation_id ?? null) ? $tombstone->installation_id : '';
                $scopeId = is_string($tombstone->scope_id ?? null) ? $tombstone->scope_id : '';
                $fileId = is_string($tombstone->file_id ?? null) ? $tombstone->file_id : '';
                $revokedAt = $tombstone->revoked_at ?? $now;

                $updated = $this->connection->table('med_files')
                    ->where('installation_id', $instId)
                    ->where('scope_id', $scopeId)
                    ->where('id', $fileId)
                    ->where(static function (Builder $q): void {
                        $q->where('status', '<>', AssetStatus::Revoked->value)
                            ->orWhereNull('revoked_at');
                    })
                    ->update([
                        'status' => AssetStatus::Revoked->value,
                        'revoked_at' => $revokedAt,
                        'updated_at' => $now,
                    ]);

                if ($updated > 0) {
                    $reRevoked += $updated;
                }

                $this->connection->table('med_tombstones')
                    ->where('id', $tombstone->id)
                    ->update(['replayed_at' => $now]);

                $replayedFileIds[] = $fileId;
            }
        });

        return new ReplayReport(
            restoreEpoch: $epoch,
            tombstonesScanned: count($replayedFileIds),
            externalImported: $imported,
            filesReRevoked: $reRevoked,
            replayedFileIds: $replayedFileIds,
        );
    }
}
