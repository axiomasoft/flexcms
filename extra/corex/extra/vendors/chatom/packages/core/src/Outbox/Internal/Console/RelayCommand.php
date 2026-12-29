<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal\Console;

use Chatom\Outbox\Internal\OutboxRelay;
use Chatom\Outbox\Internal\RelayTenant;
use Illuminate\Console\Command;
use Packman\Attributes\Internal;

/**
 * Drains the transactional outbox and completes still-open intents. Module-agnostic: every registered
 * OutboxConsumer fans out inside the claim transaction, so the command knows nothing about them. Idempotent;
 * schedule it withoutOverlapping() or run it as a worker.
 */
#[Internal]
final class RelayCommand extends Command
{
    private const int LIMIT_CAP = 500;

    protected $signature = 'chatom:relay {--limit= : Max outbox rows to drain this tick}
        {--expect-tenant= : Verify the tenant already initialized by the host}
        {--central : Require a central context without an initialized tenant}';

    protected $description = 'Drain pending outbox rows and complete open intents';

    public function handle(RelayTenant $tenants): int
    {
        $expected = $this->option('expect-tenant');
        $central = $this->option('central');

        if ($central && $expected !== null) {
            $this->components->error('--central and --expect-tenant are mutually exclusive.');

            return self::FAILURE;
        }

        if ($central || $expected !== null) {
            $tenants->verify($central ? null : $expected);
        }
        // Guard precedes definitions, schema discovery, connections and all application queries.
        $relayed = resolve(OutboxRelay::class)->process(limit: $this->limit(), explicitMode: $central || $expected !== null);

        $this->components->info("Relayed {$relayed} outbox event(s).");

        return self::SUCCESS;
    }

    private function limit(): int
    {
        $limit = $this->option('limit');

        return is_numeric($limit) && (int) $limit > 0 ? min((int) $limit, self::LIMIT_CAP) : 100;
    }
}
