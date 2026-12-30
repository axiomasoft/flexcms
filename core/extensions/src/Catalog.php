<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use FlexCMS\Extensions\Exceptions\ExtensionException;
use FlexCMS\Extensions\Internal\ExtensionScope;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Confirmed local catalogue. Network availability never grants a purchase. */
final class Catalog
{
    public static function purchases(object $scope, ?ConnectionInterface $db = null): Builder
    {
        $ext = ExtensionScope::from($scope);
        $conn = $db ?? DB::connection();

        return $conn->table('ext_purchases')
            ->where('installation_id', $ext->installationId)
            ->where('status', 'active')
            ->whereNull('revoked_at')
            ->whereRaw('(expires_at is null or expires_at > clock_timestamp())')
            ->where(static function (Builder $query) use ($ext): void {
                $query->whereNull('site_id')->orWhere('site_id', $ext->siteId);
            });
    }

    public static function grant(object $scope, string $package, ?ConnectionInterface $db = null): Builder
    {
        $ext = ExtensionScope::from($scope);
        $conn = $db ?? DB::connection();

        return $conn->table('ext_scope_grants')
            ->where($ext->scopeColumns())
            ->where('package_id', $package);
    }

    public static function confirm(
        object $scope,
        \stdClass $request,
        ?string $release = null,
        ?ConnectionInterface $db = null,
    ): \stdClass {
        $packageId = $request->package_id ?? null;
        if (! is_string($packageId) || $packageId === '') {
            throw new ExtensionException('grant', 403);
        }

        $digest = $request->digest ?? null;
        $version = $request->desired_version ?? null;
        $expected = $request->expected_ver ?? ($request->expected_version ?? null);
        $entitlementId = $request->entitlement_id ?? ($request->grant_id ?? null);

        $purchaseQuery = self::purchases($scope, $db)
            ->where('package_id', $packageId);
        if (is_string($entitlementId) && $entitlementId !== '') {
            $purchaseQuery->where('entitlement_id', $entitlementId);
        }
        if (is_string($digest) && $digest !== '') {
            $purchaseQuery->where('receipt_digest', $digest);
        }
        if (is_string($version) && $version !== '') {
            $purchaseQuery->where(static function (Builder $q) use ($version): void {
                $q->where('version', $version)->orWhere('version', '');
            });
        }

        $purchase = $purchaseQuery->sharedLock()->first();
        $grant = self::grant($scope, $packageId, $db)->lockForUpdate()->first();

        $currentVersion = 0;
        if ($grant !== null && property_exists($grant, 'grant_version') && is_int($grant->grant_version)) {
            $currentVersion = $grant->grant_version;
        }
        $reqRelease = property_exists($request, 'release_id') && is_string($request->release_id) ? $request->release_id : null;

        if ($purchase === null
            || ($release !== null && $reqRelease !== null && $reqRelease !== $release)
            || ! is_int($expected)
            || $currentVersion !== $expected
            || ($grant !== null && ($grant->revoked_at ?? null) !== null)) {
            throw new ExtensionException('grant', 403);
        }

        return $purchase;
    }
}
