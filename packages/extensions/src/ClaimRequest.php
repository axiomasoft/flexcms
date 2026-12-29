<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use FlexCMS\Extensions\Exceptions\ExtensionException;
use FlexCMS\System\Release\WriteBarrier;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Atomic 60s lease CAS / 20s heartbeat manager over `ext_requests`.
 */
final class ClaimRequest
{
    public const int LEASE_TTL_SECONDS = 60;

    public const int HEARTBEAT_INTERVAL_SECONDS = 20;

    public function next(
        ?string $installationId = null,
        ?string $restoreEpoch = null,
        ?ConnectionInterface $db = null,
    ): ?\stdClass {
        (new WriteBarrier)->assertWritable();
        $conn = $db ?? DB::connection();

        if ($installationId === null || $restoreEpoch === null) {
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

        return $row instanceof \stdClass ? $row : null;
    }

    public function owned(\stdClass $claim, ?ConnectionInterface $db = null): Builder
    {
        $conn = $db ?? DB::connection();

        return $conn->table('ext_requests')
            ->where([
                'installation_id' => $claim->installation_id,
                'site_id' => $claim->site_id,
                'action' => $claim->action,
                'operation_key' => $claim->operation_key,
                'restore_epoch' => $claim->restore_epoch,
                'stage' => $claim->stage,
                'lease_no' => $claim->lease_no,
                'lease_owner' => $claim->lease_owner,
            ])
            ->whereRaw('lease_until > clock_timestamp()');
    }

    public function renew(\stdClass $claim, ?ConnectionInterface $db = null): void
    {
        $changed = $this->owned($claim, $db)->update([
            'lease_until' => DB::raw("clock_timestamp() + interval '60 seconds'"),
        ]);
        if ($changed !== 1) {
            throw new ExtensionException('lease_lost', 409);
        }
    }

    /** @param array<string, mixed> $values */
    public function advance(
        \stdClass $claim,
        string $stage,
        array $values = [],
        ?ConnectionInterface $db = null,
    ): void {
        if (! in_array($stage, ['verified', 'prepared', 'enabled', 'rejected'], true)) {
            throw new ExtensionException('stage', 422);
        }
        $terminal = in_array($stage, ['enabled', 'rejected'], true);
        $changed = $this->owned($claim, $db)->update([
            'stage' => $stage,
            'history' => DB::raw("history || jsonb_build_array('{$stage}'::text)"),
            'lease_owner' => $terminal ? null : $claim->lease_owner,
            'lease_until' => $terminal ? null : DB::raw("clock_timestamp() + interval '60 seconds'"),
        ] + $values);
        if ($changed !== 1) {
            throw new ExtensionException('lease_lost', 409);
        }
    }
}
