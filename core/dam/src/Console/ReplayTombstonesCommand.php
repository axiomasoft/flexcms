<?php

declare(strict_types=1);

namespace Flex\Dam\Console;

use Flex\Dam\Revocation\TombstoneReplayer;
use Illuminate\Console\Command;

final class ReplayTombstonesCommand extends Command
{
    #[\Override]
    protected $signature = 'flex:media:replay-tombstones
        {--epoch= : 64-character lowercase hex restore epoch}
        {--installation= : Optional installation UUID filter}
        {--source= : Optional JSON file containing external tombstone entries}';

    #[\Override]
    protected $description = 'Replays med_tombstones for a restore epoch so revoked media assets cannot resurrect after PITR.';

    public function handle(TombstoneReplayer $replayer): int
    {
        $epoch = $this->option('epoch');
        if (! is_string($epoch) || preg_match('/\A[0-9a-f]{64}\z/D', $epoch) !== 1) {
            $this->error('Option --epoch must be a 64-character lowercase hex string.');

            return self::INVALID;
        }

        $installation = $this->option('installation');
        $installationId = is_string($installation) && $installation !== '' ? $installation : null;

        /** @var list<array{id?: string, installationId: string, scopeType: string, scopeId: string, fileId: string, fileVersion?: int|null, reason: string, restoreEpoch: string, revokedBy?: string|null, revokedAt?: string|null}> $external */
        $external = [];
        $source = $this->option('source');
        if (is_string($source) && $source !== '') {
            if (! is_file($source)) {
                $this->error("Source file not found: {$source}");

                return self::FAILURE;
            }
            $raw = file_get_contents($source);
            $decoded = is_string($raw) ? json_decode($raw, true, flags: JSON_THROW_ON_ERROR) : null;
            if (! is_array($decoded)) {
                $this->error('Source file must contain a JSON array of tombstone records.');

                return self::FAILURE;
            }
            /** @var list<array{id?: string, installationId: string, scopeType: string, scopeId: string, fileId: string, fileVersion?: int|null, reason: string, restoreEpoch: string, revokedBy?: string|null, revokedAt?: string|null}> $external */
            $external = array_values(array_filter($decoded, is_array(...)));
        }

        $report = $replayer->replayForEpoch($epoch, $installationId, $external);

        $this->info(sprintf(
            'Replayed %d tombstone(s) for epoch %s (imported=%d, reRevoked=%d).',
            $report->tombstonesScanned,
            $report->restoreEpoch,
            $report->externalImported,
            $report->filesReRevoked,
        ));

        return self::SUCCESS;
    }
}
