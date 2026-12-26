<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use FlexCMS\Sites\Auth\SiteUser;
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

    public static function confirm(SiteScope $site, \stdClass $request, string $release): \stdClass
    {
        $packageId = $request->package_id;
        if (! is_string($packageId)) {
            throw new Denied('grant');
        }
        $purchase = self::purchases($site)->where([
            'grant_id' => $request->grant_id, 'package_id' => $packageId,
            'version' => $request->desired_version, 'digest' => $request->digest,
        ])->sharedLock()->first();
        $grant = self::grant($site, $packageId)->lockForUpdate()->first();
        $user = SiteUser::fromGuard();
        if ($purchase === null || $request->release_id !== $release || ($grant->version ?? 0) !== $request->expected_version
            || $grant?->revoked_at !== null || ! $user instanceof SiteUser || $request->subject_id !== $user->principalId()) {
            throw new Denied('grant');
        }

        return $purchase;
    }
}
