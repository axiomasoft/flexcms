<?php

declare(strict_types=1);

namespace Flex\Extensions;

use Flex\Extensions\Contracts\DisablePackageAction;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Persists the extension disable decision inside Extensions' own transaction.
 * Does NOT auto-publish; publication fallback happens explicitly via PublishRelease.
 */
final class DisablePackage implements DisablePackageAction
{
    /** @param array<string, mixed> $input */
    public function handle(
        ExecutionContext $site,
        ?Principal $viewer,
        array $input,
        ?ConnectionInterface $db = null,
    ): string {
        $expected = $input['expected'] ?? null;
        $package = $input['package'] ?? null;
        $digest = $input['digest'] ?? null;
        $operation = $input['operation'] ?? null;
        if (! is_int($expected) || ! is_string($package) || ! is_string($digest) || ! is_string($operation)) {
            throw new ExtensionException('invalid', 422);
        }

        $conn = $db ?? DB::connection();

        Access::write($site, $viewer, 'disable', static function (string $release) use ($site, $viewer, $input, $expected, $package, $digest, $conn): void {
            $row = RequestInstall::intent($site, $viewer, $input, 'disable', $release);
            $inserted = $conn->table('ext_requests')->insertOrIgnore($row + [
                'stage' => 'disabled',
                'history' => '["disabled"]',
                'result_refs' => json_encode(['grant_version' => $expected + 1, 'version' => $expected + 1], JSON_THROW_ON_ERROR),
            ]);
            if ($inserted === 0) {
                RequestInstall::replay($row, $conn);

                return;
            }
            $updated = Catalog::grant($site, $package, $conn)
                ->where('digest', $digest)
                ->where('grant_version', $expected)
                ->where('enabled', true)
                ->whereNull('revoked_at')
                ->update([
                    'enabled' => false,
                    'disabled_at' => DB::raw('clock_timestamp()'),
                    'grant_version' => $expected + 1,
                    'updated_at' => DB::raw('clock_timestamp()'),
                ]);
            if ($updated !== 1) {
                throw new ExtensionException('stale', 409);
            }
        }, $conn);

        return $operation;
    }
}
