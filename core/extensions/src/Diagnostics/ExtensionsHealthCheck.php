<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Diagnostics;

use FlexCMS\System\Release\WriteBarrier;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Read-only diagnostic check for extension lease queue and write barrier state.
 */
final readonly class ExtensionsHealthCheck
{
    public function __construct(
        private ?ConnectionInterface $db = null,
    ) {}

    /** @return array{ok: bool, writeBarrierActive: bool, pendingRequests: int, expiredLeases: int} */
    public function check(): array
    {
        $barrierActive = (new WriteBarrier)->isWriteBlocked();
        $connection = $this->db ?? DB::connection();

        $pending = $connection->table('ext_requests')
            ->whereIn('stage', ['requested', 'claimed', 'verified', 'prepared'])
            ->count();

        $expired = $connection->table('ext_requests')
            ->whereIn('stage', ['claimed', 'verified', 'prepared'])
            ->whereNotNull('lease_until')
            ->whereRaw('lease_until <= clock_timestamp()')
            ->count();

        return [
            'ok' => ! $barrierActive && $expired === 0,
            'writeBarrierActive' => $barrierActive,
            'pendingRequests' => $pending,
            'expiredLeases' => $expired,
        ];
    }
}
