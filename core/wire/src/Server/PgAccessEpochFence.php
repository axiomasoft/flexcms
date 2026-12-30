<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Server;

use FlexCMS\Wire\Signing\WireContext;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use PDOException;
use RuntimeException;

final readonly class PgAccessEpochFence
{
    private string $verifyFunction;

    public function __construct(string $verifyFunction = 'access.verify_epoch_fence_'.'v1')
    {
        if (preg_match('/\A[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\z/', $verifyFunction) !== 1) {
            throw new InvalidArgumentException('Invalid epoch fence verification routine.');
        }
        $this->verifyFunction = $verifyFunction;
    }

    public function assertCurrent(
        ConnectionInterface $db,
        WireContext $identity,
        WireActiveSession $session,
        AuthzSnapshot $snapshot,
    ): void {
        if (
            $db->transactionLevel() !== 1
            || $snapshot->activeRoleVersion < 1
            || $snapshot->activeRoleVersion !== $identity->roleRevision
        ) {
            throw new PolicyEpochDriftException;
        }
        if (! $db->statement("SET LOCAL lock_timeout = '1ms'")) {
            throw new RuntimeException('Unable to bound the epoch fence lock wait.');
        }
        try {
            $sql = sprintf(
                "SELECT %s('user', ?::uuid, ?::text, ?::text, ?::uuid, ?::bigint, ?::bigint, ?::bigint) AS is_current",
                $this->verifyFunction,
            );
            $row = $db->selectOne(
                $sql,
                [
                    $identity->actorId,
                    $session->key,
                    $session->channel,
                    $identity->activeRoleId,
                    $snapshot->policyEpoch,
                    $snapshot->accessEpoch,
                    $snapshot->orgEpoch,
                ],
                false,
            );
        } catch (PDOException $error) {
            $state = $error->errorInfo[0] ?? null;
            $detail = $error->errorInfo[2] ?? '';
            if (
                $state === '55P03'
                || (
                    $state === 'P0001'
                    && is_string($detail)
                    && preg_match('/\AERROR:\s+(?:stale_authz_fence|authorization_stale_revoked)(?:[:\s]|\z)/', $detail) === 1
                )
            ) {
                throw new PolicyEpochDriftException;
            }
            throw $error;
        }
        if ($row === null || ! in_array($row->is_current ?? null, [true, ''], true)) {
            throw new PolicyEpochDriftException;
        }
    }
}
