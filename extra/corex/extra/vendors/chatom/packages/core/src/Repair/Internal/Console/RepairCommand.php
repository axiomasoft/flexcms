<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Console;

use Chatom\Actors\Data\ActorRef;
use Chatom\Repair\Contracts\Projection;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Repair\Internal\Services\ProjectionRepairRegistry;
use Chatom\Repair\Internal\Services\RepairService;
use Illuminate\Console\Command;
use Packman\Attributes\Internal;

/**
 * Checks (dry-run, the default) or rebuilds one projection for an explicit list of channel or message ids. A run
 * without ids is refused: a silent "0 checked" would read as "no drift". `--scan` is the way to discover ids: one
 * bounded, write-free page of them with its manifest and digest, never an apply.
 */
#[Internal]
final class RepairCommand extends Command
{
    protected $signature = 'chatom:repair
        {projection : PRJ-* code}
        {--space=default : Space id}
        {--id=* : Channel or message ids to check (required, repeatable)}
        {--from= : Resume after this id}
        {--digest= : Manifest digest from dry-run}
        {--actor=operator : Operator actor identifier}
        {--apply : Write the projection; omit for dry-run}
        {--scan : List one bounded page of ids the projection covers (dry-run only)}
        {--limit= : Ids per scan page, at most the scan cap}
        {--cursor= : Continue a scan after the cursor of the previous page}
        {--json : Print the manifest as JSON}';

    protected $description = 'Dry-run or apply a scoped projection repair';

    public function handle(RepairService $repair, ProjectionRepairRegistry $projections): int
    {
        $rebuilder = $projections->find($this->argument('projection'));

        if (! $rebuilder instanceof ProjectionRebuilder) {
            $this->components->error('Unknown projection. Known: '.implode(', ', $projections->values()).'.');

            return self::INVALID;
        }

        $code = $rebuilder->projection();

        if ($this->option('scan') === true) {
            return $this->scan($repair, $code);
        }

        $ids = array_values(array_filter(
            array_map(static fn (mixed $id): string => (string) $id, $this->option('id')),
            static fn (string $id): bool => $id !== '',
        ));

        if ($ids === []) {
            $this->components->error('Pass the channel or message ids to check with --id (repeatable); a repair never scans a whole space.');

            return self::INVALID;
        }

        $from = $this->option('from');
        $digest = $this->option('digest');
        $scope = new RepairScope(
            spaceId: (string) $this->option('space'),
            projection: $code,
            ids: $ids,
            actor: ActorRef::of(type: 'operator', id: (string) $this->option('actor')),
            checkpoint: is_string($from) && $from !== '' ? $from : null,
            expectedDigest: is_string($digest) && $digest !== '' ? $digest : null,
        );

        $manifest = $this->option('apply') === true
            ? $repair->apply($scope)
            : $repair->dryRun($scope);

        if ($this->option('json') === true) {
            $this->line(json_encode($manifest->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            $this->report($manifest, $scope);
        }

        return $manifest->reason === null || $manifest->reason === '' ? self::SUCCESS : self::FAILURE;
    }

    private function scan(RepairService $repair, Projection $code): int
    {
        if ($this->option('apply') === true) {
            $this->components->error('--scan only lists ids and never writes. Apply the ids it printed with --id=<id> --digest=<digest> --apply.');

            return self::INVALID;
        }

        $limit = $this->option('limit');
        $cursor = $this->option('cursor');
        $scope = new RepairScope(
            spaceId: (string) $this->option('space'),
            projection: $code,
            ids: [],
            actor: ActorRef::of(type: 'operator', id: (string) $this->option('actor')),
        );

        try {
            $manifest = $repair->scan(
                scope: $scope,
                limit: is_numeric($limit) && (int) $limit > 0 ? (int) $limit : RepairService::SCAN_LIMIT_CAP,
                cursor: is_string($cursor) && $cursor !== '' ? $cursor : null,
            );
        } catch (RepairRefusedException $exception) {
            $this->components->error("{$code->value}: scan refused [{$exception->errorCode()}] ({$exception->getMessage()}).");

            return self::FAILURE;
        }

        if ($this->option('json') === true) {
            $this->line(json_encode($manifest->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return $manifest->reason === null || $manifest->reason === '' ? self::SUCCESS : self::FAILURE;
        }

        $this->reportScan($manifest);

        return $manifest->reason === null || $manifest->reason === '' ? self::SUCCESS : self::FAILURE;
    }

    private function reportScan(RepairManifest $manifest): void
    {
        $scan = is_array($manifest->extra['scan'] ?? null) ? $manifest->extra['scan'] : [];
        $next = is_string($scan['next_cursor'] ?? null) ? $scan['next_cursor'] : null;
        $subject = "{$manifest->projection->value} in space [{$manifest->spaceId}]";
        $summary = "{$subject}: {$manifest->count} id(s) scanned, {$manifest->drifted} drifted.";
        $manifest->drifted > 0 ? $this->components->warn($summary) : $this->components->info($summary);
        $this->components->twoColumnDetail('Digest', $manifest->digest);
        $this->components->twoColumnDetail('Next cursor', $next ?? 'none (last page)');

        if ($manifest->drifted > 0) {
            $options = array_map(static fn (string $id): string => '--id='.escapeshellarg($id), $manifest->ids);
            $this->line("  Apply with: php artisan chatom:repair {$manifest->projection->value} --space={$manifest->spaceId} ".implode(' ', $options)." --digest={$manifest->digest} --apply");
        }

        if ($next !== null) {
            $this->line("  Next page: php artisan chatom:repair {$manifest->projection->value} --space={$manifest->spaceId} --scan --cursor={$next}");
        }
    }

    private function report(RepairManifest $manifest, RepairScope $scope): void
    {
        $subject = "{$manifest->projection->value} in space [{$manifest->spaceId}]";

        if ($manifest->outcome === RepairOutcome::Refused) {
            $this->components->error("{$subject}: refused ({$manifest->reason}).");

            if (str_starts_with((string) $manifest->reason, 'digest_')) {
                $this->line('  Run a dry-run with the same ids and pass its digest with --digest.');
            }

            return;
        }

        if ($manifest->outcome === RepairOutcome::Applied) {
            $applied = $manifest->extra['applied'] ?? $manifest->count;
            $this->components->info("{$subject}: rebuilt ".(is_int($applied) ? $applied : $manifest->count)." of {$manifest->count} id(s).");

            return;
        }

        $summary = "{$subject}: {$manifest->count} id(s) checked, {$manifest->drifted} drifted.";
        $manifest->drifted > 0 ? $this->components->warn($summary) : $this->components->info($summary);
        $this->components->twoColumnDetail('Digest', $manifest->digest);

        if ($manifest->drifted > 0) {
            $options = array_map(static fn (string $id): string => '--id='.escapeshellarg($id), $scope->canonicalIds());

            if ($scope->checkpoint !== null) {
                $options[] = '--from='.escapeshellarg($scope->checkpoint);
            }

            $this->line("  Apply with: php artisan chatom:repair {$manifest->projection->value} --space={$manifest->spaceId} ".implode(' ', $options)." --digest={$manifest->digest} --apply");
        }
    }
}
