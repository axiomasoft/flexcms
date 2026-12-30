<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Server;

use Illuminate\Database\ConnectionInterface;

interface EpochFenceReaderInterface
{
    /**
     * Invokes the host cell's SECURITY DEFINER epoch fence verification routine
     * inside an active tenant transaction.
     *
     * No authorization provider calls, Redis, remote calls or second SQL connection
     * are allowed in this phase.
     *
     * @throws PolicyEpochDriftException on drift
     * @throws \PDOException SQL failures, including P0001 stale_authz_fence
     */
    public function assertCurrent(ConnectionInterface $transaction, WireCall $call, AuthzSnapshot $snapshot): void;
}
