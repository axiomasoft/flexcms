<?php

declare(strict_types=1);

namespace Flex\Extensions;

use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Extensions\Packman\EnsureHandler;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Trust\Verify\Data\TrustRoots;
use Flex\Trust\Verify\TrustException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Tenant\Enums\IsolationMode;

final readonly class ApplyPackage
{
    public function __construct(
        private ClaimRequest $leases,
        private PackageStore $store,
        private EnsureHandler $handler,
    ) {}

    /**
     * Applies a claimed extension request using strict lease CAS fencing.
     * Data packages never execute DDL or PHP and never auto-publish drafts.
     *
     * @param  ?(callable(\stdClass): string)  $bytesProvider
     */
    public function handle(
        \stdClass $claim,
        ?ExecutionContext $scope = null,
        ?Principal $actor = null,
        ?TrustRoots $roots = null,
        ?callable $bytesProvider = null,
        ?ConnectionInterface $db = null,
    ): void {
        $conn = $db ?? DB::connection();

        try {
            $installationId = $claim->installation_id ?? null;
            $siteId = $claim->site_id ?? null;
            $restoreEpoch = $claim->restore_epoch ?? null;
            $subjectId = $claim->subject_id ?? null;
            if (! is_string($installationId) || $installationId === ''
                || ! is_string($siteId) || $siteId === ''
                || ! is_string($restoreEpoch) || preg_match('/\A[0-9a-f]{64}\z/D', $restoreEpoch) !== 1
                || ! is_string($subjectId) || $subjectId === '') {
                throw new ExtensionException('forbidden', 403);
            }

            $extScope = $scope ?? new ExecutionContext(
                installationId: $installationId,
                tenantId: $installationId,
                isolationMode: IsolationMode::Single,
                scope: new ScopeDimension($installationId, 'site', $siteId),
                locale: 'ru',
                channel: 'cli',
                restoreEpoch: $restoreEpoch,
                appId: ExecutionContext::defaultAppIdForInstallation($installationId),
            );

            if ($extScope->restoreEpoch !== $restoreEpoch) {
                throw new ExtensionException('lease_lost', 409);
            }

            $this->apply($extScope, $actor, $claim, $roots, $bytesProvider, $conn);
        } catch (ExtensionException|TrustException $e) {
            if ($e instanceof ExtensionException && $e->errorCode === 'lease_lost') {
                throw $e;
            }
            $reason = match (true) {
                $e instanceof ExtensionException && in_array($e->errorCode, [
                    'data_package_ddl_forbidden',
                    'handler',
                    'digest',
                    'package',
                    'offline',
                    'storage',
                    'conflict',
                    'grant',
                ], true) => $e->errorCode,
                $e instanceof TrustException => 'invalid_signature_or_data',
                default => 'forbidden',
            };
            $this->leases->advance($claim, 'rejected', ['error_code' => $reason], $conn);
            throw new ExtensionException($reason, $e instanceof ExtensionException ? $e->httpStatus : 422, $e->getMessage(), $e);
        }
    }

    /** @param ?(callable(\stdClass): string) $bytesProvider */
    private function apply(
        ExecutionContext $scope,
        ?Principal $actor,
        \stdClass $claim,
        ?TrustRoots $roots,
        ?callable $bytesProvider,
        ConnectionInterface $conn,
    ): void {
        $purchase = Access::write($scope, $actor, 'install', function (string $release) use ($scope, $claim, $conn): \stdClass {
            $this->lock($claim, $conn);

            return Catalog::confirm($scope, $claim, $release, $conn);
        }, $conn);

        $data = $bytesProvider !== null && $roots instanceof TrustRoots
            ? $this->store->verifyDataPackage($bytesProvider($purchase), $roots, $purchase)
            : $this->store->read($purchase, true, $roots);

        if (($claim->stage ?? '') === 'claimed') {
            $this->leases->advance($claim, 'verified', [], $conn);
            $claim->stage = 'verified';
        }

        $digest = property_exists($purchase, 'receipt_digest') && is_string($purchase->receipt_digest)
            ? $purchase->receipt_digest
            : (property_exists($claim, 'digest') && is_string($claim->digest) ? $claim->digest : '');
        $version = property_exists($purchase, 'version') && is_string($purchase->version) && $purchase->version !== ''
            ? $purchase->version
            : (property_exists($claim, 'desired_version') && is_string($claim->desired_version) ? $claim->desired_version : '');
        $publisher = property_exists($purchase, 'publisher') && is_string($purchase->publisher) ? $purchase->publisher : '';
        $packageId = property_exists($purchase, 'package_id') && is_string($purchase->package_id) ? $purchase->package_id : '';
        $entitlementId = property_exists($purchase, 'entitlement_id') && is_string($purchase->entitlement_id) ? $purchase->entitlement_id : null;

        Access::write($scope, $actor, 'install', function (string $release) use ($scope, $claim, $packageId, $version, $digest, $publisher, $data, $conn): void {
            $this->lock($claim, $conn);
            Catalog::confirm($scope, $claim, $release, $conn);

            $key = ['installation_id' => $scope->installationId, 'package_id' => $packageId];
            $packageRow = $key + [
                'version' => $version,
                'digest' => $digest,
                'kind' => 'data',
                'status' => 'prepared',
                'publisher' => $publisher,
                'renderer' => 'notice.v1',
                'manifest_json' => json_encode($data, JSON_THROW_ON_ERROR),
                'installed_at' => DB::raw('clock_timestamp()'),
            ];
            $conn->table('ext_packages')->insertOrIgnore($packageRow);
            $exists = $conn->table('ext_packages')
                ->where($key)
                ->where('version', $version)
                ->where('digest', $digest)
                ->exists();
            $publisherMismatch = $publisher !== ''
                && $conn->table('ext_packages')->where($key)->where('publisher', '<>', $publisher)->exists();
            if (! $exists || $publisherMismatch) {
                throw new ExtensionException('conflict', 409);
            }
            $this->leases->advance($claim, 'prepared', [], $conn);
        }, $conn);
        $claim->stage = 'prepared';

        $this->handler->handle($claim, $conn);
        if (function_exists('event')) {
            event('extensions.handler.ready', [$claim->operation_key]);
        }

        // A worker that lost lease ownership never enables or updates a shared grant.
        Access::write($scope, $actor, 'install', function (string $release) use ($scope, $claim, $purchase, $packageId, $version, $digest, $publisher, $entitlementId, $conn): void {
            $this->lock($claim, $conn);
            $confirmed = Catalog::confirm($scope, $claim, $release, $conn);
            $handlerEnabled = $this->handler->enabled();
            if (! $handlerEnabled
                || ($confirmed->entitlement_id ?? null) !== ($purchase->entitlement_id ?? null)
                || ($confirmed->package_id ?? null) !== $packageId
                || ($confirmed->receipt_digest ?? null) !== $digest
                || (($confirmed->publisher ?? '') !== $publisher)) {
                throw new ExtensionException('grant', 403);
            }

            $expectedVersion = $claim->expected_ver ?? ($claim->expected_version ?? null);
            if (! is_int($expectedVersion) || $expectedVersion < 0 || $packageId === '') {
                throw new ExtensionException('grant', 403);
            }

            $nextVersion = $expectedVersion + 1;
            $values = [
                'digest' => $digest,
                'grant_version' => $nextVersion,
                'enabled' => true,
                'entitlement_id' => $entitlementId,
                'disabled_at' => null,
                'updated_at' => DB::raw('clock_timestamp()'),
            ];

            $count = $expectedVersion === 0
                ? $conn->table('ext_scope_grants')->insertOrIgnore($values + [
                    'installation_id' => $scope->installationId,
                    'scope_type' => $scope->scope->scopeType,
                    'scope_id' => $scope->scope->scopeId,
                    'package_id' => $packageId,
                ])
                : Catalog::grant($scope, $packageId, $conn)
                    ->where('grant_version', $expectedVersion)
                    ->whereNull('revoked_at')
                    ->update($values);

            if ($count !== 1) {
                throw new ExtensionException('conflict', 409);
            }

            $conn->table('ext_packages')
                ->where('installation_id', $scope->installationId)
                ->where('package_id', $packageId)
                ->where('version', $version)
                ->update(['status' => 'active']);

            $this->leases->advance($claim, 'enabled', [
                'result_refs' => json_encode(['grant_version' => $nextVersion, 'version' => $nextVersion], JSON_THROW_ON_ERROR),
            ], $conn);
        }, $conn);
    }

    private function lock(\stdClass $claim, ConnectionInterface $conn): void
    {
        $row = $this->leases->owned($claim, $conn)->where([
            'input_hash' => $claim->input_hash,
            'expected_ver' => $claim->expected_ver,
        ])->lockForUpdate()->first();
        if ($row === null) {
            throw new ExtensionException('lease_lost', 409);
        }
    }
}
