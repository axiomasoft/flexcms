<?php

declare(strict_types=1);

namespace Flex\Foundation\Messaging\Console;

use Flex\Foundation\Messaging\OutboxEventProcessor;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * Claims pending `sys_outbox_events` rows, delivers them to every subscribed module
 * consumer inside each event's reconstructed ExecutionContext, and records per-consumer receipts.
 */
final class WorkEventsCommand extends Command
{
    protected $signature = 'flex:events:work
        {--once : Run a single dispatch pass and exit}
        {--limit=50 : Maximum events to claim per pass (1-1000)}
        {--lease=30 : Lease duration in seconds}
        {--sleep=1 : Seconds to wait between empty passes in daemon mode}
        {--database= : Database connection name (default: app default)}
        {--json : Emit machine-readable JSON summary}';

    protected $description = 'Deliver pending sys_outbox_events to subscribed module consumers.';

    private bool $stopping = false;

    public function handle(OutboxEventProcessor $processor, ConnectionResolverInterface $connections): int
    {
        $limitOpt = $this->option('limit');
        $leaseOpt = $this->option('lease');
        $sleepOpt = $this->option('sleep');

        $limit = is_numeric($limitOpt) ? (int) $limitOpt : 50;
        $lease = is_numeric($leaseOpt) ? (int) $leaseOpt : 30;
        $sleep = is_numeric($sleepOpt) ? (int) $sleepOpt : 1;

        if ($limit < 1 || $limit > 1000) {
            $this->error('The --limit option must be between 1 and 1000.');

            return self::INVALID;
        }
        if ($lease < 1) {
            $this->error('The --lease option must be >= 1.');

            return self::INVALID;
        }
        if ($sleep < 1) {
            $this->error('The --sleep option must be >= 1.');

            return self::INVALID;
        }

        $connectionName = $this->option('database');
        $conn = $connections->connection(is_string($connectionName) && $connectionName !== '' ? $connectionName : null);
        $once = $this->option('once') === true;
        $workerId = 'events-worker-'.Str::uuid7();

        if (! $once) {
            $this->listenForShutdown();
        }

        $reaped = 0;
        $claimed = 0;
        $sent = 0;
        $deduplicated = 0;
        $failed = 0;
        $leaseLost = 0;

        do {
            $result = $processor->processOnce($conn, $workerId, $limit, $lease);
            $reaped += $result->reapedCount;
            $claimed += $result->claimedCount;
            $sent += $result->sentCount;
            $deduplicated += $result->deduplicatedCount;
            $failed += $result->failedCount;
            $leaseLost += $result->leaseLostCount;

            if (! $this->stopping && ! $once && $result->claimedCount === 0) {
                Sleep::sleep($sleep);
            }
        } while (! $this->stopping && ! $once);

        if ($this->option('json') === true) {
            $this->line(json_encode([
                'ok' => true,
                'reaped' => $reaped,
                'claimed' => $claimed,
                'sent' => $sent,
                'deduplicated' => $deduplicated,
                'failed' => $failed,
                'leaseLost' => $leaseLost,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'flex:events:work: reaped %d; claimed %d; sent %d; deduplicated %d; failed %d; leaseLost %d.',
            $reaped,
            $claimed,
            $sent,
            $deduplicated,
            $failed,
            $leaseLost,
        ));

        return self::SUCCESS;
    }

    private function listenForShutdown(): void
    {
        if (! extension_loaded('pcntl')) {
            return;
        }

        pcntl_async_signals(true);

        foreach ([SIGTERM, SIGINT] as $signal) {
            pcntl_signal($signal, function (): void {
                $this->stopping = true;
            });
        }
    }
}
