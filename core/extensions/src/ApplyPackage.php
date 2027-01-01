<?php

declare(strict_types=1);

namespace Flex\Extensions;

use Flex\Extensions\Data\PackageLease;
use Flex\Extensions\Data\PackagePurchase;
use Flex\Extensions\Enums\PackageAction;
use Flex\Extensions\Enums\RequestStage;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Extensions\Packman\EnsureHandler;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Trust\Verify\Data\TrustRoots;
use Flex\Trust\Verify\TrustException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Expression;

final readonly class ApplyPackage
{
    public function __construct(
        private ClaimRequest $leases,
        private PackageStore $store,
        private EnsureHandler $handler,
        private ExtensionTransaction $writes,
        private ConnectionResolverInterface $connections,
        private Dispatcher $events,
    ) {}

    /**
     * Package verification and Packman activation may block. Do both outside SQL transactions,
     * then renew the authority, purchase and lease checks before changing a shared grant.
     *
     * @param  ?(callable(PackagePurchase): string)  $bytesProvider
     */
    public function handle(
        PackageLease $claim,
        ExecutionContext $scope,
        ?Principal $actor,
        ?TrustRoots $roots = null,
        ?callable $bytesProvider = null,
        ?ConnectionInterface $db = null,
    ): void {
        $conn = $db ?? $this->connections->connection();
        $intent = $claim->intent;
        if ($scope->restoreEpoch !== $intent->restoreEpoch || $scope->installationId !== $intent->installationId
            || $scope->scope->scopeId !== $intent->siteId || $scope->scope->scopeType !== 'site') {
            throw new ExtensionException('lease_lost', 409);
        }

        try {
            if (! $actor instanceof Principal || $actor->principalId() !== $intent->subjectId || $intent->action === PackageAction::Disable) {
                throw new ExtensionException('forbidden', 403);
            }

            $purchase = $this->writes->run($scope, $actor, $intent->action->ability(), function (ConnectionInterface $db, string $release) use ($scope, $claim): PackagePurchase {
                return $this->confirm($scope, $claim, $db, $release);
            }, $conn);

            $data = $bytesProvider !== null && $roots instanceof TrustRoots
                ? $this->store->verifyDataPackage($bytesProvider($purchase), $roots, $purchase)
                : $this->store->read($purchase, true, $roots);
            if (($data['version'] ?? null) !== $intent->version) {
                throw new ExtensionException('package', 422);
            }
            if ($claim->stage === RequestStage::Claimed) {
                $claim = $this->leases->advance($claim, RequestStage::Verified, db: $conn);
            }

            $claim = $this->writes->run($scope, $actor, $intent->action->ability(), function (ConnectionInterface $db, string $release) use ($scope, $claim, $purchase, $data): PackageLease {
                $this->confirm($scope, $claim, $db, $release, $purchase);

                return $this->prepare($claim, $purchase, $data, $db);
            }, $conn);

            $this->handler->handle($claim, $conn);
            $this->events->dispatch('extensions.handler.ready', [$intent->operationKey]);

            $this->writes->run($scope, $actor, $intent->action->ability(), function (ConnectionInterface $db, string $release) use ($scope, $claim, $purchase): void {
                $this->confirm($scope, $claim, $db, $release, $purchase);
                if (! $this->handler->enabled()) {
                    throw new ExtensionException('grant', 403);
                }
                $this->enable($scope, $claim, $purchase, $db);
            }, $conn);
        } catch (ExtensionException|TrustException $e) {
            if ($e instanceof ExtensionException && $e->errorCode === 'lease_lost') {
                throw $e;
            }
            $reason = match (true) {
                $e instanceof ExtensionException && in_array($e->errorCode, [
                    'data_package_ddl_forbidden', 'handler', 'digest', 'package', 'offline', 'storage', 'conflict', 'grant',
                ], true) => $e->errorCode,
                $e instanceof TrustException => 'invalid_signature_or_data',
                default => 'forbidden',
            };
            $this->leases->advance($claim, RequestStage::Rejected, ['error_code' => $reason], $conn);
            throw new ExtensionException($reason, $e instanceof ExtensionException ? $e->httpStatus : 422, $e->getMessage(), $e);
        }
    }

    private function confirm(ExecutionContext $scope, PackageLease $claim, ConnectionInterface $db, string $release, ?PackagePurchase $verified = null): PackagePurchase
    {
        $row = $this->leases->owned($claim, $db)->lockForUpdate()->first(['lease_no']);
        if ($row === null) {
            throw new ExtensionException('lease_lost', 409);
        }

        $purchase = Catalog::confirm($scope, $claim->intent, $release, $db);
        if ($verified instanceof PackagePurchase && ! $verified->matches($purchase)) {
            throw new ExtensionException('grant', 403);
        }

        return $purchase;
    }

    /** @param array<string, mixed> $data */
    private function prepare(PackageLease $claim, PackagePurchase $purchase, array $data, ConnectionInterface $db): PackageLease
    {
        $key = [
            'installation_id' => $claim->intent->installationId,
            'package_id' => $purchase->packageId,
            'version' => $claim->intent->version,
            'digest' => $purchase->digest,
            'publisher' => $purchase->publisher,
        ];
        $db->table('ext_packages')->insertOrIgnore($key + [
            'kind' => 'data',
            'status' => 'prepared',
            'renderer' => 'notice.v1',
            'manifest_json' => json_encode($data, JSON_THROW_ON_ERROR),
            'installed_at' => new Expression('clock_timestamp()'),
        ]);
        if (! $db->table('ext_packages')->where($key)->whereIn('status', ['prepared', 'active'])->exists()
            || $db->table('ext_packages')->where('installation_id', $claim->intent->installationId)
                ->where('package_id', $purchase->packageId)->where('publisher', '<>', $purchase->publisher)->exists()) {
            throw new ExtensionException('conflict', 409);
        }

        // A reclaimed prepared request still needs verification, but no second transition.
        return $claim->stage === RequestStage::Prepared ? $claim : $this->leases->advance($claim, RequestStage::Prepared, db: $db);
    }

    private function enable(ExecutionContext $scope, PackageLease $claim, PackagePurchase $purchase, ConnectionInterface $db): void
    {
        $expectedVersion = $claim->intent->expectedVersion;
        $nextVersion = $expectedVersion + 1;
        $values = [
            'digest' => $purchase->digest,
            'grant_version' => $nextVersion,
            'enabled' => true,
            'entitlement_id' => $purchase->entitlementId,
            'disabled_at' => null,
            'updated_at' => new Expression('clock_timestamp()'),
        ];
        $count = $expectedVersion === 0
            ? $db->table('ext_scope_grants')->insertOrIgnore($values + [
                'installation_id' => $scope->installationId,
                'scope_type' => $scope->scope->scopeType,
                'scope_id' => $scope->scope->scopeId,
                'package_id' => $purchase->packageId,
            ])
            : Catalog::grant($scope, $purchase->packageId, $db)
                ->where('grant_version', $expectedVersion)
                ->whereNull('revoked_at')
                ->update($values);

        if ($count !== 1) {
            throw new ExtensionException('conflict', 409);
        }

        $activated = $db->table('ext_packages')
            ->where('installation_id', $scope->installationId)
            ->where('package_id', $purchase->packageId)
            ->where('version', $claim->intent->version)
            ->where('digest', $purchase->digest)
            ->whereIn('status', ['prepared', 'active'])
            ->update(['status' => 'active']);
        if ($activated !== 1) {
            throw new ExtensionException('conflict', 409);
        }

        $this->leases->advance($claim, RequestStage::Enabled, [
            'result_refs' => json_encode(['grant_version' => $nextVersion, 'version' => $nextVersion], JSON_THROW_ON_ERROR),
        ], $db);
    }
}
