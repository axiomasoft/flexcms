<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use CoreX\Context\Contracts\TenantContextResolver;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Extensions\Packman\HandlerPolicy;
use FlexCMS\Publication\Contracts\ExtensionGate;
use FlexCMS\Sites\{SiteScope, Viewer};
use Illuminate\Support\Facades\DB;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Throwable;

final class ReadGrant implements ExtensionGate
{
    public function __construct(private readonly ?ExtensionGate $prior = null) {}

    /** Publication keys fallbackPackages by package. Pin the exact binding, including its generation. */
    public static function reference(string $id, string $digest, int $version): string
    {
        return "$id@$digest#$version";
    }

    public function palette(SiteScope $site, Viewer $viewer, string $id): ?array
    {
        Access::check($site, $viewer, 'write');
        $entry = $this->current($site, $id);
        if (!$entry) {
            return null;
        }
        [$grant, $data] = $entry;
        return [
            'placement' => new Placement('notice-1', 'extension.notice', 1, 'default',
                overrides: ['text' => $data['values']['caption']], origin: ['package' => $id, 'digest' => $grant->digest]),
            'binding' => [
                'package' => self::reference($id, $grant->digest, $grant->version), 'packageId' => $id,
                'blockType' => 'extension.notice', 'grantVersion' => $grant->version, 'digest' => $grant->digest,
            ],
        ];
    }

    public function forRender(SiteScope $scope, string $package, int $grantVersion): array
    {
        if (!str_contains($package, '@') && $this->prior) {
            return $this->prior->forRender($scope, $package, $grantVersion);
        }
        $id = explode('@', $package, 2)[0];
        $grant = $this->current($scope, $id)[0] ?? null;
        $allowed = $grant && $grant->version === $grantVersion
            && self::reference($id, $grant->digest, $grantVersion) === $package;
        return ['allowed' => $allowed, 'fallback' => !$allowed, 'grantVersion' => $grant->version ?? 0,
            'reason' => $allowed ? 'allowed' : 'unavailable'];
    }

    private function current(SiteScope $site, string $id): ?array
    {
        try {
            if (!app()->bound(SiteScope::class) || app(SiteScope::class) != $site) {
                return null;
            }
            $grant = Catalog::grant($site, $id)->whereNull('disabled_at')->whereNull('revoked_at')
                ->when(DB::transactionLevel(), fn ($query) => $query->sharedLock())->first();
            if (!$grant) {
                return null;
            }
            $purchase = Catalog::purchases($site)->where('grant_id', $grant->grant_id)
                ->where('package_id', $id)->where('digest', $grant->digest)
                ->when(DB::transactionLevel(), fn ($query) => $query->sharedLock())->first();
            if (!$purchase || !DB::table('ext_packages')->where('installation_id', $site->installationId)
                ->where('package_id', $id)->where('digest', $grant->digest)->where('version', $purchase->version)
                ->where('publisher', $purchase->publisher)->exists()
                || !app(ModuleRegistry::class)->isActive(HandlerPolicy::MODULE, app(TenantContextResolver::class)->current())) {
                return null;
            }
            return [$grant, app(PackageStore::class)->read($purchase)];
        } catch (Throwable) {
            return null;
        }
    }
}
