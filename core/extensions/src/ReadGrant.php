<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use FlexCMS\Extensions\Contracts\DocumentPlacementPort;
use FlexCMS\Extensions\Internal\ExtensionScope;
use FlexCMS\Extensions\Packman\HandlerPolicy;
use FlexCMS\Foundation\Context\Contracts\TenantContextResolver;
use FlexCMS\Trust\Verify\Data\TrustRoots;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Throwable;

final class ReadGrant
{
    public function __construct(
        private readonly ?ConnectionInterface $db = null,
        private readonly ?DocumentPlacementPort $placements = null,
    ) {}

    /** Publication keys fallbackPackages by package. Pin the exact binding, including its generation. */
    public static function reference(string $id, string $digest, int $version): string
    {
        return "$id@$digest#$version";
    }

    /** @return array{placement: object, binding: array{package: string, packageId: string, blockType: string, grantVersion: int, digest: string}}|null */
    public function palette(
        object $site,
        ?object $viewer,
        string $id,
        ?TrustRoots $roots = null,
        ?ConnectionInterface $db = null,
    ): ?array {
        Access::check($site, $viewer, 'write');
        $entry = $this->current($site, $id, $roots, $db ?? $this->db);
        if ($entry === null) {
            return null;
        }
        [$grant, $data] = $entry;
        $values = $data['values'] ?? null;
        $caption = is_array($values) ? ($values['caption'] ?? null) : null;
        $digest = $grant->digest ?? null;
        $version = $grant->grant_version ?? ($grant->version ?? null);
        if (! is_string($caption) || ! is_string($digest) || ! is_int($version)) {
            return null;
        }

        $port = $this->placements ?? (function_exists('app') && app()->bound(DocumentPlacementPort::class)
            ? app(DocumentPlacementPort::class)
            : null);
        $placement = $port instanceof DocumentPlacementPort
            ? $port->createPlacement(
                instance: 'notice-1',
                type: 'extension.notice',
                schemaVersion: 1,
                variant: 'default',
                overrides: ['text' => $caption],
                origin: ['package' => $id, 'digest' => $digest],
            )
            : (object) [
                'instance' => 'notice-1',
                'type' => 'extension.notice',
                'schemaVersion' => 1,
                'variant' => 'default',
                'overrides' => ['text' => $caption],
                'origin' => ['package' => $id, 'digest' => $digest],
            ];

        return [
            'placement' => $placement,
            'binding' => [
                'package' => self::reference($id, $digest, $version),
                'packageId' => $id,
                'blockType' => 'extension.notice',
                'grantVersion' => $version,
                'digest' => $digest,
            ],
        ];
    }

    /** @return array{allowed: bool, fallback: bool, grantVersion: int, reason: string} */
    public function forRender(
        object $scope,
        string $package,
        int $grantVersion,
        ?TrustRoots $roots = null,
        ?ConnectionInterface $db = null,
    ): array {
        $id = explode('@', $package, 2)[0];
        $grant = $this->currentGrantRow($scope, $id, $db ?? $this->db);
        $version = $grant instanceof \stdClass && is_int($grant->grant_version ?? null) ? $grant->grant_version : 0;
        $digest = $grant instanceof \stdClass && is_string($grant->digest ?? null) ? $grant->digest : '';
        $allowed = $grant instanceof \stdClass
            && ($grant->enabled ?? false) === true
            && $version === $grantVersion
            && self::reference($id, $digest, $grantVersion) === $package;

        if ($allowed && $roots instanceof TrustRoots) {
            $entry = $this->current($scope, $id, $roots, $db ?? $this->db);
            $allowed = $entry !== null;
        }

        return [
            'allowed' => $allowed,
            'fallback' => ! $allowed,
            'grantVersion' => $version,
            'reason' => $allowed ? 'allowed' : 'unavailable',
        ];
    }

    private function currentGrantRow(object $scope, string $id, ?ConnectionInterface $db): ?\stdClass
    {
        try {
            $conn = $db ?? DB::connection();
            $ext = ExtensionScope::from($scope);
            $grant = Catalog::grant($ext, $id, $conn)
                ->where('enabled', true)
                ->whereNull('disabled_at')
                ->whereNull('revoked_at')
                ->when($conn->transactionLevel() > 0, static fn ($query) => $query->sharedLock())
                ->first();
            if (! $grant instanceof \stdClass) {
                return null;
            }
            $purchase = Catalog::purchases($ext, $conn)
                ->where('package_id', $id)
                ->where('receipt_digest', $grant->digest)
                ->when($conn->transactionLevel() > 0, static fn ($query) => $query->sharedLock())
                ->first();
            if ($purchase === null) {
                return null;
            }
            $pkgExists = $conn->table('ext_packages')
                ->where('installation_id', $ext->installationId)
                ->where('package_id', $id)
                ->where('digest', $grant->digest)
                ->where('status', 'active')
                ->exists();
            if (! $pkgExists) {
                return null;
            }
            if (function_exists('app') && app()->bound(ModuleRegistry::class) && app()->bound(TenantContextResolver::class)) {
                if (! app(ModuleRegistry::class)->isActive(HandlerPolicy::MODULE, app(TenantContextResolver::class)->current())) {
                    return null;
                }
            }

            return $grant;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{0: \stdClass, 1: array<string, mixed>}|null */
    private function current(object $scope, string $id, ?TrustRoots $roots, ?ConnectionInterface $db): ?array
    {
        try {
            $conn = $db ?? DB::connection();
            $ext = ExtensionScope::from($scope);
            $grant = $this->currentGrantRow($ext, $id, $conn);
            if (! $grant instanceof \stdClass) {
                return null;
            }
            $pkg = $conn->table('ext_packages')
                ->where('installation_id', $ext->installationId)
                ->where('package_id', $id)
                ->where('digest', $grant->digest)
                ->first();
            if ($pkg !== null && is_string($pkg->manifest_json ?? null) && $pkg->manifest_json !== '{}') {
                $decoded = json_decode($pkg->manifest_json, true, flags: JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    /** @var array<string, mixed> $decoded */
                    return [$grant, $decoded];
                }
            }
            $purchase = Catalog::purchases($ext, $conn)
                ->where('package_id', $id)
                ->where('receipt_digest', $grant->digest)
                ->first();
            if ($purchase === null) {
                return null;
            }

            return [$grant, app(PackageStore::class)->read($purchase, false, $roots)];
        } catch (Throwable) {
            return null;
        }
    }
}
