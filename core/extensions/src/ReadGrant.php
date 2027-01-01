<?php

declare(strict_types=1);

namespace Flex\Extensions;

use Flex\Extensions\Contracts\DocumentPlacementPort;
use Flex\Extensions\Data\GrantedPackage;
use Flex\Extensions\Data\PackagePurchase;
use Flex\Extensions\Enums\ActivationProfile;
use Flex\Extensions\Enums\ExtensionAbility;
use Flex\Extensions\Packman\HandlerPolicy;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Kernel\Support\TypedValue;
use Flex\Trust\Verify\Data\TrustRoots;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\JoinClause;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Throwable;

final readonly class ReadGrant
{
    public function __construct(
        private Access $access,
        private ConnectionResolverInterface $connections,
        private ModuleRegistry $modules,
        private TenantContextResolver $contexts,
        private PackageStore $store,
        private ActivationProfile $profile,
        private ?DocumentPlacementPort $placements = null,
    ) {}

    /** Publication pins the exact binding, including its grant generation. */
    public static function reference(string $id, string $digest, int $version): string
    {
        return "$id@$digest#$version";
    }

    /** @return array{placement: object, binding: array{package: string, packageId: string, blockType: string, grantVersion: int, digest: string}}|null */
    public function palette(
        ExecutionContext $site,
        ?Principal $viewer,
        string $id,
        ?TrustRoots $roots = null,
        ?ConnectionInterface $db = null,
    ): ?array {
        $this->access->check($site, $viewer, ExtensionAbility::Read);
        if (! $this->placements instanceof DocumentPlacementPort) {
            return null;
        }
        $entry = $this->current($site, $id, $db);
        if (! $entry instanceof GrantedPackage) {
            return null;
        }
        $values = $this->manifest($entry, $roots)['values'] ?? null;
        $caption = is_array($values) ? ($values['caption'] ?? null) : null;
        if (! is_string($caption)) {
            return null;
        }
        $digest = $entry->purchase->digest;
        $version = $entry->grantVersion;

        return [
            'placement' => $this->placements->createPlacement(
                instance: 'notice-1',
                type: 'extension.notice',
                schemaVersion: 1,
                variant: 'default',
                overrides: ['text' => $caption],
                origin: ['package' => $id, 'digest' => $digest],
            ),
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
        ExecutionContext $scope,
        string $package,
        int $grantVersion,
        ?TrustRoots $roots = null,
        ?ConnectionInterface $db = null,
    ): array {
        $id = explode('@', $package, 2)[0];
        $grant = $this->current($scope, $id, $db);
        $allowed = $grant instanceof GrantedPackage
            && $grant->grantVersion === $grantVersion
            && self::reference($id, $grant->purchase->digest, $grantVersion) === $package
            && (! $roots instanceof TrustRoots || $this->manifest($grant, $roots) !== null);

        return [
            'allowed' => $allowed,
            'fallback' => ! $allowed,
            'grantVersion' => $grant->grantVersion ?? 0,
            'reason' => $allowed ? 'allowed' : 'unavailable',
        ];
    }

    /** One statement gives the grant, purchase and active package the same PostgreSQL snapshot. */
    private function current(ExecutionContext $scope, string $id, ?ConnectionInterface $db): ?GrantedPackage
    {
        try {
            $conn = $db ?? $this->connections->connection();
            $grant = Catalog::grant($scope, $id, $conn)
                ->where('enabled', true)
                ->whereNull('disabled_at')
                ->whereNull('revoked_at');
            $row = $conn->table('ext_packages as pkg')
                ->joinSub($grant, 'g', static function (JoinClause $join): void {
                    $join->on('g.installation_id', 'pkg.installation_id')
                        ->on('g.package_id', 'pkg.package_id')
                        ->on('g.digest', 'pkg.digest');
                })
                ->joinSub(Catalog::purchases($scope, $conn), 'p', static function (JoinClause $join): void {
                    $join->on('p.installation_id', 'g.installation_id')
                        ->on('p.package_id', 'g.package_id')
                        ->on('p.receipt_digest', 'g.digest')
                        ->on('p.entitlement_id', 'g.entitlement_id');
                })
                ->where('pkg.status', 'active')
                ->when($conn->transactionLevel() > 0, static fn ($query) => $query->sharedLock())
                ->first(['g.grant_version', 'pkg.manifest_json', 'p.*']);
            if ($row === null || ! $this->profile->accepts(TypedValue::text($row->profile, true))
                || ! $this->modules->isActive(HandlerPolicy::MODULE, $this->contexts->current())) {
                return null;
            }

            return new GrantedPackage(PackagePurchase::fromRow($row), TypedValue::integer($row->grant_version), TypedValue::text($row->manifest_json, true));
        } catch (Throwable) {
            // Unavailable storage or module state must select the publication fallback.
            return null;
        }
    }

    /** @return array<string, mixed>|null */
    private function manifest(GrantedPackage $grant, ?TrustRoots $roots): ?array
    {
        try {
            if ($grant->manifest === '{}') {
                return $this->store->read($grant->purchase, false, $roots);
            }
            $decoded = json_decode($grant->manifest, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                return null;
            }

            /** @var array<string, mixed> $decoded */
            return $decoded;
        } catch (Throwable) {
            return null;
        }
    }
}
