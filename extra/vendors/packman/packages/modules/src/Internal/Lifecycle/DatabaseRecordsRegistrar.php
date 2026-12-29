<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Lifecycle;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Packman\Attributes\Internal;
use Packman\Modules\Contracts\Lifecycle\RecordsRegistrar;
use Psr\Clock\ClockInterface;

/**
 * DB-backed {@see RecordsRegistrar} over `mod_records`. `$connection` is
 * null (the app's default — correct in production) unless a caller pins an
 * explicit name (tests).
 *
 * @internal spec: D12
 */
#[Internal]
final readonly class DatabaseRecordsRegistrar implements RecordsRegistrar
{
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private ?string $connection = null,
        private string $recordsTable = 'mod_records',
    ) {}

    /** @param  array<string, mixed>  $meta */
    public function claim(string $module, string $recordType, string $reference, array $meta = []): void
    {
        OwnedSchemaGuard::assertValidClaim($recordType, $reference);

        $now = $this->clock->now()->format('Y-m-d H:i:s.u');
        $encodedMeta = json_encode($meta, JSON_THROW_ON_ERROR);
        $connection = $this->connections->connection($this->connection);
        $identity = ['module_name' => $module, 'record_type' => $recordType, 'reference' => $reference];

        // Re-claiming is idempotent (EnableHook retries): upsert updates meta and
        // updated_at in place while preserving original created_at so purge order stays stable.
        try {
            $connection->table($this->recordsTable)->upsert(
                values: [
                    ...$identity,
                    'meta' => $encodedMeta,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                uniqueBy: ['module_name', 'record_type', 'reference'],
                update: ['meta', 'updated_at'],
            );
        } catch (QueryException $exception) {
            if (! $connection instanceof Connection || $connection->getDriverName() !== 'sqlite'
                || stripos($exception->getMessage(), 'ON CONFLICT') === false) {
                throw $exception;
            }

            $updated = $connection->table($this->recordsTable)
                ->where($identity)
                ->update([
                    'meta' => $encodedMeta,
                    'updated_at' => $now,
                ]);

            if ($updated === 0) {
                $connection->table($this->recordsTable)->insert([
                    ...$identity,
                    'meta' => $encodedMeta,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function release(string $module, string $recordType, string $reference): void
    {
        $this->connections->connection($this->connection)->table($this->recordsTable)
            ->where('module_name', $module)
            ->where('record_type', $recordType)
            ->where('reference', $reference)
            ->delete();
    }
}
