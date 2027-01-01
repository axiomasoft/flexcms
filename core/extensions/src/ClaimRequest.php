<?php

declare(strict_types=1);

namespace Flex\Extensions;

use Flex\Extensions\Data\PackageLease;
use Flex\Extensions\Enums\RequestStage;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\System\Release\WriteBarrier;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Str;

/**
 * Atomic 60s lease CAS / 20s heartbeat manager over `ext_requests`.
 */
final readonly class ClaimRequest
{
    public const int LEASE_TTL_SECONDS = 60;

    public const int HEARTBEAT_INTERVAL_SECONDS = 20;

    public function __construct(private WriteBarrier $barrier, private ConnectionResolverInterface $connections) {}

    public function next(
        string $installationId,
        string $restoreEpoch,
        ?ConnectionInterface $db = null,
    ): ?PackageLease {
        $this->barrier->assertWritable();
        $conn = $db ?? $this->connections->connection();

        if (! Str::isUuid($installationId) || preg_match('/^[0-9a-f]{64}$/D', $restoreEpoch) !== 1) {
            throw new ExtensionException('lease_scope_missing', 422);
        }

        $owner = (string) Str::uuid7();
        $row = $conn->transaction(static fn () => $conn->selectOne(<<<'SQL'
            WITH due AS (
                SELECT installation_id, site_id, action, operation_key
                FROM ext_requests
                WHERE installation_id = ?::uuid
                  AND restore_epoch = ?
                  AND stage IN ('requested', 'claimed', 'verified', 'prepared')
                  AND available_at <= statement_timestamp()
                  AND (lease_until IS NULL OR lease_until <= clock_timestamp())
                ORDER BY available_at, package_id
                LIMIT 1
                FOR UPDATE SKIP LOCKED
            )
            UPDATE ext_requests r
            SET lease_no = lease_no + 1,
                lease_owner = ?::uuid,
                lease_until = clock_timestamp() + interval '60 seconds',
                stage = CASE WHEN r.stage = 'requested' THEN 'claimed' ELSE r.stage END,
                history = r.history || jsonb_build_array('claim:' || (r.lease_no + 1))
            FROM due d
            WHERE (r.installation_id, r.site_id, r.action, r.operation_key)
                = (d.installation_id, d.site_id, d.action, d.operation_key)
            RETURNING r.*
            SQL, [$installationId, $restoreEpoch, $owner], false));

        return $row instanceof \stdClass ? PackageLease::fromRow($row) : null;
    }

    public function owned(PackageLease $claim, ?ConnectionInterface $db = null): Builder
    {
        $conn = $db ?? $this->connections->connection();

        return $conn->table('ext_requests')
            ->where($claim->intent->fields() + [
                'stage' => $claim->stage->value,
                'lease_no' => $claim->number,
                'lease_owner' => $claim->owner,
            ])
            ->whereRaw('lease_until > clock_timestamp()');
    }

    public function renew(PackageLease $claim, ?ConnectionInterface $db = null): void
    {
        $changed = $this->owned($claim, $db)->update([
            'lease_until' => new Expression("clock_timestamp() + interval '60 seconds'"),
        ]);
        if ($changed !== 1) {
            throw new ExtensionException('lease_lost', 409);
        }
    }

    /** @param array<string, mixed> $values */
    public function advance(
        PackageLease $claim,
        RequestStage $stage,
        array $values = [],
        ?ConnectionInterface $db = null,
    ): PackageLease {
        if (! $claim->stage->accepts($stage)) {
            throw new ExtensionException('stage', 422);
        }
        $terminal = in_array($stage, [RequestStage::Enabled, RequestStage::Rejected], true);
        $changed = $this->owned($claim, $db)->update([
            'stage' => $stage->value,
            'history' => new Expression("history || jsonb_build_array('{$stage->value}'::text)"),
            'lease_owner' => $terminal ? null : $claim->owner,
            'lease_until' => $terminal ? null : new Expression("clock_timestamp() + interval '60 seconds'"),
        ] + $values);
        if ($changed !== 1) {
            throw new ExtensionException('lease_lost', 409);
        }

        return new PackageLease($claim->intent, $stage, $claim->number, $claim->owner);
    }
}
