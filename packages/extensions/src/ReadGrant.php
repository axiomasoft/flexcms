<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use CoreX\Context\Contracts\TenantContextResolver;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Extensions\Packman\HandlerPolicy;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Throwable;

final class ReadGrant
{
    public function __construct() {}

    /** Publication keys fallbackPackages by package. Pin the exact binding, including its generation. */
    public static function reference(string $id, string $digest, int $version): string
    {
        return "$id@$digest#$version";
    }

    /** @return array{placement: Placement, binding: array{package: string, packageId: string, blockType: string, grantVersion: int, digest: string}}|null */
    public function palette(SiteScope $site, Viewer $viewer, string $id): ?array
    {
        Access::check($site, $viewer, 'write');
        $entry = $this->current($site, $id);
        if ($entry === null) {
            return null;
        }
        [$grant, $data] = $entry;
        $values = $data['values'] ?? null;
        $caption = is_array($values) ? ($values['caption'] ?? null) : null;
        $digest = $grant->digest ?? null;
        $version = $grant->version ?? null;
        if (! is_string($caption) || ! is_string($digest) || ! is_int($version)) {
            return null;
        }

        return [
            'placement' => new Placement('notice-1', 'extension.notice', 1, 'default',
                overrides: ['text' => $caption], origin: ['package' => $id, 'digest' => $digest]),
            'binding' => [
                'package' => self::reference($id, $digest, $version), 'packageId' => $id,
                'blockType' => 'extension.notice', 'grantVersion' => $version, 'digest' => $digest,
            ],
        ];
    }

    /** @return array{allowed: bool, fallback: bool, grantVersion: int, reason: string} */
    public function forRender(SiteScope $scope, string $package, int $grantVersion): array
    {
        $id = explode('@', $package, 2)[0];
        $grant = $this->current($scope, $id)[0] ?? null;
        $version = $grant !== null && is_int($grant->version ?? null) ? $grant->version : 0;
        $digest = $grant !== null && is_string($grant->digest ?? null) ? $grant->digest : '';
        $allowed = $grant !== null && $version === $grantVersion
            && self::reference($id, $digest, $grantVersion) === $package;

        return ['allowed' => $allowed, 'fallback' => ! $allowed, 'grantVersion' => $version,
            'reason' => $allowed ? 'allowed' : 'unavailable'];
    }

    /** @return array{0: \stdClass, 1: array<string, mixed>}|null */
    private function current(SiteScope $site, string $id): ?array
    {
        try {
            if (! app()->bound(SiteScope::class) || ! app(SiteScope::class)->equals($site)) {
                return null;
            }
            $grant = Catalog::grant($site, $id)->whereNull('disabled_at')->whereNull('revoked_at')
                ->when(DB::transactionLevel(), fn ($query) => $query->sharedLock())->first();
            if ($grant === null) {
                return null;
            }
            $purchase = Catalog::purchases($site)->where('grant_id', $grant->grant_id)
                ->where('package_id', $id)->where('digest', $grant->digest)
                ->when(DB::transactionLevel(), fn ($query) => $query->sharedLock())->first();
            if ($purchase === null || ! DB::table('ext_packages')->where('installation_id', $site->installationId)
                ->where('package_id', $id)->where('digest', $grant->digest)->where('version', $purchase->version)
                ->where('publisher', $purchase->publisher)->exists()
                || ! app(ModuleRegistry::class)->isActive(HandlerPolicy::MODULE, app(TenantContextResolver::class)->current())) {
                return null;
            }

            return [$grant, app(PackageStore::class)->read($purchase)];
        } catch (Throwable) {
            return null;
        }
    }
}
