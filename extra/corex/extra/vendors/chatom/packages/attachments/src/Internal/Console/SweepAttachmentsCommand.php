<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Console;

use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Models\Attachment;
use Chatom\ChatManager;
use Chatom\Configuration\Data\DriverSettings;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Override;
use Packman\Attributes\Internal;
use Throwable;

/** Reclaim blobs left by uploads interrupted before validation completed. */
#[Internal]
final class SweepAttachmentsCommand extends Command
{
    #[Override]
    protected $signature = 'chatom:attachments:sweep {--minutes=60 : Minimum age of an unfinished upload} {--validated-minutes= : Optional age for unused validated uploads}';

    #[Override]
    protected $description = 'Delete abandoned attachment blobs and mark their staging rows deleted';

    public function handle(SpaceDefinitions $spaces, SpaceTransactions $transactions, ChatManager $manager, DriverSettings $drivers): int
    {
        $minutes = filter_var($this->option('minutes'), FILTER_VALIDATE_INT);

        if ($minutes === false || $minutes < 0) {
            $this->components->error('The --minutes option must be a nonnegative integer.');

            return self::FAILURE;
        }

        $validatedOption = $this->option('validated-minutes');
        $validatedMinutes = $validatedOption === null ? null : filter_var($validatedOption, FILTER_VALIDATE_INT);

        if ($validatedMinutes === false || ($validatedMinutes !== null && $validatedMinutes < 0)) {
            $this->components->error('The --validated-minutes option must be a nonnegative integer.');

            return self::FAILURE;
        }

        $cutoff = now()->subMinutes($minutes);
        $validatedCutoff = $validatedMinutes === null ? null : now()->subMinutes($validatedMinutes);
        $visited = [];
        $cleaned = 0;
        $failed = 0;

        foreach ($spaces->all() as $space) {
            $location = $space->connectionName().'|'.$space->table('attachments');

            if (isset($visited[$location])) {
                continue;
            }

            $visited[$location] = true;
            $spaceId = SpaceId::from($space->getId());
            $connection = $transactions->connection($spaceId);

            if (! $connection->getSchemaBuilder()->hasTable($space->table('attachments'))) {
                continue;
            }

            /** @var class-string<Attachment> $class */
            $class = $space->model('attachment');
            $model = new $class;

            // A space without a model of its own would sweep the default space's table: its rows stay until one is bound.
            if ($model->getTable() !== $space->table('attachments')) {
                continue;
            }

            $keyName = $model->getKeyName();
            $lastId = null;

            while (true) {
                try {
                    /** @var list<array{id: int|string, state: MediaState, storage_key: ?string, storage_driver: ?string}> $claimed */
                    $claimed = $transactions->run($spaceId, function () use ($model, $keyName, $cutoff, $validatedCutoff, $lastId): array {
                        $query = $model->newQuery()
                            ->tap(static fn (Builder $query) => $query->getQuery()->whereNull('message_id'))
                            ->whereNotNull('created_at')
                            ->where(function (Builder $query) use ($cutoff, $validatedCutoff): void {
                                $query->where(function (Builder $unfinished) use ($cutoff): void {
                                    $unfinished->tap(static fn (Builder $query) => $query->getQuery()->whereIn('state', [MediaState::Staging->value, MediaState::Failed->value]))
                                        ->where('created_at', '<=', $cutoff);
                                });

                                if ($validatedCutoff !== null) {
                                    $query->orWhere(function (Builder $validated) use ($validatedCutoff): void {
                                        $validated->where('state', MediaState::Validated->value)
                                            ->where('created_at', '<=', $validatedCutoff);
                                    });
                                }
                            })
                            ->orderBy($keyName)
                            ->limit(200);

                        if ($lastId !== null) {
                            $query->where($keyName, '>', $lastId);
                        }

                        $rows = $query
                            ->tap(static fn (Builder $query) => $query->getQuery()->lockForUpdate())
                            ->get([$keyName, 'state', 'storage_key', 'storage_driver']);

                        if ($rows->isEmpty()) {
                            return [];
                        }

                        $batch = [];
                        $claimIds = [];

                        foreach ($rows as $row) {
                            $key = $row->getKey();

                            if (! is_int($key) && ! is_string($key)) {
                                continue;
                            }

                            $state = $row->state;
                            $batch[] = [
                                'id' => $key,
                                'state' => $state,
                                'storage_key' => $row->storage_key,
                                'storage_driver' => $row->storage_driver,
                            ];

                            if ($state !== MediaState::Failed) {
                                $claimIds[] = $key;
                            }
                        }

                        if ($claimIds !== []) {
                            $model->newQuery()
                                ->whereIn($keyName, $claimIds)
                                ->whereNull('message_id')
                                ->update([
                                    'state' => MediaState::Failed->value,
                                    'updated_at' => $model->freshTimestampString(),
                                ]);
                        }

                        return $batch;
                    });
                } catch (Throwable) {
                    $failed++;

                    break;
                }

                if ($claimed === []) {
                    break;
                }

                $lastId = array_last($claimed)['id'];
                $deletedIds = [];
                /** @var array<string, list<int|string>> $restoreByState */
                $restoreByState = [];

                // Phase 2: delete storage blobs outside any DB transaction.
                foreach ($claimed as $entry) {
                    try {
                        $storageKey = $entry['storage_key'];

                        if ($storageKey !== null) {
                            $name = ($entry['storage_driver'] !== null && $entry['storage_driver'] !== '' ? $entry['storage_driver'] : null)
                                ?? ($space->driverOverride('storage') ?? $drivers->storage);
                            $driver = $manager->storageDriver($name);

                            if (! $driver->delete($storageKey)) {
                                $failed++;

                                if ($entry['state'] !== MediaState::Failed) {
                                    $restoreByState[$entry['state']->value][] = $entry['id'];
                                }

                                continue;
                            }
                        }

                        $deletedIds[] = $entry['id'];
                    } catch (Throwable) {
                        $failed++;

                        if ($entry['state'] !== MediaState::Failed) {
                            $restoreByState[$entry['state']->value][] = $entry['id'];
                        }
                    }
                }

                // Phase 3: batch-mark deleted blobs as Deleted and restore any failed non-Failed rows.
                $nowString = $model->freshTimestampString();

                if ($deletedIds !== []) {
                    try {
                        $model->newQuery()
                            ->whereIn($keyName, $deletedIds)
                            ->where('state', MediaState::Failed->value)
                            ->update([
                                'state' => MediaState::Deleted->value,
                                'updated_at' => $nowString,
                            ]);
                        $cleaned += count($deletedIds);
                    } catch (Throwable) {
                        $failed += count($deletedIds);
                    }
                }

                foreach ($restoreByState as $originalState => $restoreIds) {
                    try {
                        $model->newQuery()
                            ->whereIn($keyName, $restoreIds)
                            ->where('state', MediaState::Failed->value)
                            ->update([
                                'state' => $originalState,
                                'updated_at' => $nowString,
                            ]);
                    } catch (Throwable) {
                        // Leave Failed so a subsequent sweep retries the blob.
                    }
                }

                if (count($claimed) < 200) {
                    break;
                }
            }
        }

        $this->components->info("Cleaned {$cleaned} abandoned attachment(s); {$failed} pending retry.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
