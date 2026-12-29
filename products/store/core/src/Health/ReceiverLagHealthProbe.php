<?php

declare(strict_types=1);

namespace FlexStore\Core\Health;

use Commerz\Schema\TableNames;
use FlexStore\Core\Events\OrderPlacedConsumer;
use Illuminate\Database\DatabaseManager;

/**
 * Pure commerce outbox lag probe (no FlexCMS\System dependency).
 * cms-bridge adapts this to FlexCMS\System\Release\Contracts\HealthProbeContributor.
 */
final readonly class ReceiverLagHealthProbe
{
    public function __construct(
        private TableNames $tables,
        private DatabaseManager $db,
    ) {}

    public function probeName(): string
    {
        return 'receiver';
    }

    public function lag(): int
    {
        $table = $this->tables->table('outbox_messages');

        return $this->db->connection('pgsql')->table($table)
            ->where('type', OrderPlacedConsumer::EVENT_TYPE)
            ->whereNull('delivered_at')
            ->count();
    }

    /** @param array<string, mixed> $metrics */
    public function check(array &$metrics): bool
    {
        $metrics['receiverLag'] = $this->lag();

        return $metrics['receiverLag'] === 0;
    }
}
