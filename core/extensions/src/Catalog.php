<?php

declare(strict_types=1);

namespace Flex\Extensions;

use Flex\Extensions\Data\PackageIntent;
use Flex\Extensions\Data\PackagePurchase;
use Flex\Extensions\Enums\PackageAction;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/** Confirmed local catalogue. Network availability never grants a purchase. */
final class Catalog
{
    public static function purchases(ExecutionContext $scope, ConnectionInterface $db): Builder
    {
        return $db->table('ext_purchases')
            ->where('installation_id', $scope->installationId)
            ->where('status', 'active')
            ->whereNull('revoked_at')
            ->whereRaw('(expires_at is null or expires_at > clock_timestamp())')
            ->where(static function (Builder $query) use ($scope): void {
                $query->whereNull('site_id')->orWhere('site_id', $scope->scope->scopeId);
            });
    }

    public static function grants(ExecutionContext $scope, ConnectionInterface $db): Builder
    {
        return $db->table('ext_scope_grants')
            ->where('installation_id', $scope->installationId)
            ->where('scope_type', $scope->scope->scopeType)
            ->where('scope_id', $scope->scope->scopeId);
    }

    public static function grant(ExecutionContext $scope, string $package, ConnectionInterface $db): Builder
    {
        return self::grants($scope, $db)->where('package_id', $package);
    }

    public static function confirm(
        ExecutionContext $scope,
        PackageIntent $request,
        string $release,
        ConnectionInterface $db,
    ): PackagePurchase {
        $packageId = $request->packageId;
        $digest = $request->digest;
        $version = $request->version;
        $expected = $request->expectedVersion;
        $entitlementId = $request->entitlementId;
        if ($digest === null || $digest === '' || $request->release !== $release
            || $request->siteId !== $scope->scope->scopeId || $request->installationId !== $scope->installationId) {
            throw new ExtensionException('grant', 403);
        }

        $purchaseQuery = self::purchases($scope, $db)
            ->where('package_id', $packageId);
        if (is_string($entitlementId) && $entitlementId !== '') {
            $purchaseQuery->where('entitlement_id', $entitlementId);
        }
        $purchaseQuery->where('receipt_digest', $digest);
        if ($version !== '') {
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

        if ($purchase === null
            || ($request->action === PackageAction::Enable && (($grant->enabled ?? null) !== false || ($grant->digest ?? null) !== $digest))
            || $currentVersion !== $expected
            || ($grant !== null && ($grant->revoked_at ?? null) !== null)) {
            throw new ExtensionException('grant', 403);
        }

        return PackagePurchase::fromRow($purchase);
    }
}
