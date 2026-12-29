<?php

declare(strict_types=1);

namespace Commerz\Operations\Internal\Console;

use Commerz\Configuration\CommerzOptions;
use Commerz\Schema\TableNames;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Packman\Attributes\Internal;

/** Removes idempotency receipts and delivered outbox messages older than `commerz.operations.receipt_ttl_days`. */
#[Description('Delete expired Commerz idempotency receipts and delivered outbox messages.')]
#[Internal]
#[Signature('commerz:operations:prune')]
final class PruneOperationsCommand extends Command
{
    private const int CHUNK = 5000;

    public function handle(CommerzOptions $options, TableNames $tables, ConnectionResolverInterface $connections): int
    {
        $connection = $connections->connection($tables->connection());
        $days = $options->receiptTtlDays;

        $receipts = $this->pruneReceipts($connection, $tables->table('operation_receipts'), $days);
        $messages = $this->prune($connection, $tables->table('outbox_messages'), 'delivered_at', $days);

        $this->components->info("Pruned {$receipts} receipts and {$messages} delivered outbox messages older than {$days} days.");

        return self::SUCCESS;
    }

    /** Protects successful confirmed-checkout receipts (and unknown confirm schemas) from TTL pruning. */
    private function pruneReceipts(ConnectionInterface $connection, string $table, int $days): int
    {
        $total = 0;

        do {
            $deleted = $connection->delete(
                "delete from {$table} where ctid in ("
                ."select ctid from {$table} where created_at < now() - make_interval(days => ?) "
                ."and not (scope = 'sales.confirm_offer.v1' and (result is null or result->>'status' = 'placed' or result->>'schema' is distinct from 'confirm_offer_receipt.v1')) "
                .'limit ?)',
                [$days, self::CHUNK],
            );
            $total += $deleted;
        } while ($deleted === self::CHUNK);

        return $total;
    }

    /** Deletes in chunks so a large backlog never holds one long lock. */
    private function prune(ConnectionInterface $connection, string $table, string $column, int $days): int
    {
        $total = 0;

        do {
            $deleted = $connection->delete(
                "delete from {$table} where ctid in (select ctid from {$table} where {$column} < now() - make_interval(days => ?) limit ?)",
                [$days, self::CHUNK],
            );
            $total += $deleted;
        } while ($deleted === self::CHUNK);

        return $total;
    }
}
