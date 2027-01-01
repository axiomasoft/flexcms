<?php

declare(strict_types=1);

namespace Flex\Extensions\Diagnostics;

use Flex\Kernel\Support\TypedValue;
use Flex\System\Release\WriteBarrier;
use Illuminate\Database\ConnectionInterface;

/**
 * Read-only diagnostic check for extension lease queue and write barrier state.
 */
final readonly class ExtensionsHealthCheck
{
    public function __construct(
        private WriteBarrier $barrier,
        private ConnectionInterface $db,
    ) {}

    /** @return array{ok: bool, writeBarrierActive: bool, pendingRequests: int, expiredLeases: int} */
    public function check(): array
    {
        $barrierActive = $this->barrier->isWriteBlocked();
        $totals = $this->db->table('ext_requests')
            ->whereIn('stage', ['requested', 'claimed', 'verified', 'prepared'])
            ->selectRaw('count(*) AS pending, count(*) FILTER (WHERE lease_until <= clock_timestamp()) AS expired')
            ->first();
        $pending = TypedValue::integer($totals->pending ?? null);
        $expired = TypedValue::integer($totals->expired ?? null);

        return [
            'ok' => ! $barrierActive && $expired === 0,
            'writeBarrierActive' => $barrierActive,
            'pendingRequests' => $pending,
            'expiredLeases' => $expired,
        ];
    }
}
