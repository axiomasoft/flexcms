<?php

declare(strict_types=1);

namespace Flex\Extensions;

use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class RequestInstall
{
    /**
     * Records an idempotent install/enable intent guarded by `ext_requests_pending_uq`.
     *
     * @param  array<string, mixed>  $input
     */
    public function handle(
        ExecutionContext $scope,
        ?Principal $actor,
        array $input,
        ?ConnectionInterface $db = null,
    ): string {
        $operation = $input['operation'] ?? null;
        if (! is_string($operation) || $operation === '') {
            throw new ExtensionException('invalid', 422);
        }
        $action = is_string($input['action'] ?? null) ? $input['action'] : 'install';
        if (! in_array($action, ['install', 'enable'], true)) {
            throw new ExtensionException('invalid', 422);
        }

        $conn = $db ?? DB::connection();

        return Access::write($scope, $actor, 'install', static function (string $release) use ($scope, $actor, $input, $operation, $action, $conn): string {
            $row = self::intent($scope, $actor, $input, $action, $release);
            $existing = $conn->table('ext_requests')
                ->where('installation_id', $row['installation_id'])
                ->where('site_id', $row['site_id'])
                ->where('action', $row['action'])
                ->where('operation_key', $row['operation_key'])
                ->first();
            if ($existing !== null) {
                self::replay($row, $conn);

                return $operation;
            }

            try {
                $conn->table('ext_requests')->insert($row);
            } catch (QueryException $e) {
                if ((string) $e->getCode() === '23505') {
                    throw new ExtensionException('pending_request_exists', 409, 'A pending request already exists for this package.', $e);
                }
                throw $e;
            }

            Catalog::confirm($scope, (object) $row, $release, $conn);

            return $operation;
        }, $conn);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function intent(
        ExecutionContext $scope,
        ?Principal $actor,
        array $input,
        string $action,
        string $release,
    ): array {
        $subjectId = Access::check($scope, $actor, $action === 'disable' ? 'disable' : 'install');
        $inputRelease = $input['release'] ?? $release;
        if (($input['action'] ?? $action) !== $action || ($inputRelease !== $release)) {
            throw new ExtensionException('stale', 409);
        }

        $package = $input['package'] ?? null;
        $version = $input['version'] ?? null;
        $digest = $input['digest'] ?? null;
        $operation = $input['operation'] ?? null;
        $expected = $input['expected'] ?? 0;
        $entitlement = $input['purchase'] ?? ($input['entitlement_id'] ?? null);

        if (! is_string($package) || $package === ''
            || ! is_string($version) || $version === ''
            || ! is_string($digest) || preg_match('/^[0-9a-f]{64}$/D', $digest) !== 1
            || ! is_string($operation) || $operation === ''
            || ! is_int($expected) || $expected < 0) {
            throw new ExtensionException('invalid', 422);
        }

        return [
            'installation_id' => $scope->installationId,
            'site_id' => $scope->scope->scopeId,
            'action' => $action,
            'operation_key' => $operation,
            'package_id' => $package,
            'desired_version' => $version,
            'expected_ver' => $expected,
            'input_hash' => hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)),
            'restore_epoch' => $scope->restoreEpoch,
            'available_at' => DB::raw('clock_timestamp()'),
            'subject_id' => self::isUuid($subjectId) ? $subjectId : null,
            'entitlement_id' => is_string($entitlement) && self::isUuid($entitlement) ? $entitlement : null,
            'digest' => $digest,
            'release_id' => $release,
        ];
    }

    /** @param array<string, mixed> $row */
    public static function replay(array $row, ?ConnectionInterface $db = null): void
    {
        $conn = $db ?? DB::connection();
        $match = array_intersect_key($row, array_flip([
            'installation_id',
            'site_id',
            'action',
            'operation_key',
            'input_hash',
        ]));
        if (! $conn->table('ext_requests')->where($match)->exists()) {
            throw new ExtensionException('conflict', 409);
        }
    }

    private static function isUuid(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/iD', $value) === 1;
    }
}
