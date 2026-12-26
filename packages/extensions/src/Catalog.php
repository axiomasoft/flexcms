<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use FlexCMS\Sites\Contracts\ProfileRuntimeContext;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** The test issuer owns the confirmed local catalogue. Network availability never grants a purchase. */
final class Catalog
{
    public static function purchases(SiteScope $site): Builder
    {
        return DB::table('ext_purchases')->where($site->key()->columns())
            ->where('profile', app(ProfileRuntimeContext::class)->profile())->whereNull('revoked_at')
            ->whereRaw('(expires_at is null or expires_at > clock_timestamp())');
    }

    public static function grant(SiteScope $site, string $package): Builder
    {
        return DB::table('ext_site_grants')->where($site->key()->columns())->where('package_id', $package);
    }

    public static function confirm(SiteScope $site, object $request, string $release): object
    {
        $purchase = self::purchases($site)->where([
            'grant_id' => $request->grant_id, 'package_id' => $request->package_id,
            'version' => $request->desired_version, 'digest' => $request->digest,
        ])->sharedLock()->first();
        $grant = self::grant($site, $request->package_id)->lockForUpdate()->first();
        if (! $purchase || $request->release_id !== $release || ($grant->version ?? 0) !== $request->expected_version
            || $grant?->revoked_at !== null || $request->subject_id !== auth()->user()->principalId()) {
            throw new Denied('grant');
        }

        return $purchase;
    }
}
