<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use CoreX\Context\Contracts\PhysicalBindingVerifier;
use CoreX\Context\Contracts\ScopeAuthority;
use CoreX\Context\Contracts\TenantContextResolver;
use FlexCMS\Sites\Context\InstallationMarker;
use FlexCMS\Sites\Denied;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ClaimRequest
{
    public function next(): ?\stdClass
    {
        if (! app()->runningInConsole() || (bool) request()->attributes->get('sites.http')) {
            throw new Denied;
        }
        $context = app(TenantContextResolver::class)->current();
        $binding = app(ScopeAuthority::class)->resolve($context->account);
        if ($binding->mode !== 'open') {
            throw new Denied;
        }
        app(PhysicalBindingVerifier::class)->verify($binding, $context, DB::connection());
        $host = app(InstallationMarker::class)->on(DB::connection());
        if (! property_exists($host, 'installation_id')) {
            throw new Denied;
        }
        $installationId = $host->installation_id;

        $row = DB::transaction(fn () => DB::selectOne(<<<'SQL'
            WITH due AS (
                SELECT installation_id, site_id, action, operation_key FROM ext_requests
                WHERE installation_id = ? AND restore_epoch = ?
                  AND stage IN ('requested','claimed','verified','prepared')
                  AND available_at <= statement_timestamp()
                  AND (lease_until IS NULL OR lease_until <= clock_timestamp())
                ORDER BY available_at, package_id LIMIT 1 FOR UPDATE SKIP LOCKED
            )
            UPDATE ext_requests r SET lease_no = lease_no + 1, lease_owner = ?,
                lease_until = clock_timestamp() + interval '60 seconds',
                stage = CASE WHEN stage = 'requested' THEN 'claimed' ELSE stage END,
                history = history || jsonb_build_array('claim:' || (lease_no+1))
            FROM due d WHERE (r.installation_id,r.site_id,r.action,r.operation_key)
                           = (d.installation_id,d.site_id,d.action,d.operation_key)
            RETURNING r.*
            SQL, [$installationId, $binding->restoreEpoch, (string) Str::uuid()], false));

        return $row instanceof \stdClass ? $row : null;
    }

    public function owned(\stdClass $claim): Builder
    {
        return DB::table('ext_requests')->where([
            'installation_id' => $claim->installation_id, 'site_id' => $claim->site_id,
            'action' => $claim->action, 'operation_key' => $claim->operation_key,
            'restore_epoch' => $claim->restore_epoch, 'stage' => $claim->stage,
            'lease_no' => $claim->lease_no, 'lease_owner' => $claim->lease_owner,
        ])->whereRaw('lease_until > clock_timestamp()');
    }

    public function renew(\stdClass $claim): void
    {
        if ($this->owned($claim)->update(['lease_until' => DB::raw("clock_timestamp() + interval '60 seconds'")]) !== 1) {
            throw new Denied('lease_lost', 409);
        }
    }

    /** @param  array<string, mixed>  $values */
    public function advance(\stdClass $claim, string $stage, array $values = []): void
    {
        if (! in_array($stage, ['verified', 'prepared', 'enabled', 'rejected'], true)) {
            throw new Denied('stage');
        }
        $terminal = in_array($stage, ['enabled', 'rejected'], true);
        $changed = $this->owned($claim)->update([
            'stage' => $stage,
            'history' => DB::raw("history || jsonb_build_array('$stage'::text)"),
            'lease_owner' => $terminal ? null : $claim->lease_owner,
            'lease_until' => $terminal ? null : DB::raw("clock_timestamp() + interval '60 seconds'"),
        ] + $values);
        if ($changed !== 1) {
            throw new Denied('lease_lost', 409);
        }
    }
}
