<?php

declare(strict_types=1);

namespace Flex\Extensions;

use Closure;
use Flex\Access\Contracts\AccessChecker;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Extensions\Internal\ExtensionScope;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\System\Contracts\InstallationMarkerReader;
use Flex\System\Release\WriteBarrier;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Fail-closed authorization gate for per-site extension mutations (`install`, `disable`, `manage`).
 * Never bypasses {@see AccessChecker} for any principal.
 */
final class Access
{
    public static function check(object $scope, ?object $actor, string $right): string
    {
        $principal = $actor;
        if ($principal === null && function_exists('app') && app()->bound(Guard::class)) {
            $principal = app(Guard::class)->user();
        }

        $extScope = ExtensionScope::from($scope);
        if ($extScope->installationId === '' || $extScope->siteId === '') {
            throw new ExtensionException('forbidden', 403);
        }

        if (! $principal instanceof Principal) {
            throw new ExtensionException('forbidden', 403);
        }

        $checker = function_exists('app') && app()->bound(AccessChecker::class)
            ? app(AccessChecker::class)
            : null;
        if (! $checker instanceof AccessChecker) {
            throw new ExtensionException('forbidden', 403);
        }

        $normalized = str_starts_with($right, 'extensions.') ? $right : 'extensions.'.$right;
        if (! $checker->allowed($principal, ExtensionsModule::ENTITY_KEY, $normalized)
            && ! $checker->allowed($principal, ExtensionsModule::ENTITY_KEY, $right)
            && ! $checker->allowed($principal, 'sit.node', $right)) {
            throw new ExtensionException('forbidden', 403);
        }

        return $principal->principalId();
    }

    /**
     * @template T
     *
     * @param  Closure(string): T  $work
     * @return T
     */
    public static function write(
        object $scope,
        ?object $actor,
        string $right,
        Closure $work,
        ?ConnectionInterface $db = null,
    ): mixed {
        (new WriteBarrier)->assertWritable();
        self::check($scope, $actor, $right);

        $extScope = ExtensionScope::from($scope);
        $conn = $db ?? DB::connection();

        return $conn->transaction(static function () use ($extScope, $actor, $right, $work, $conn) {
            $activeRelease = 'b1';
            if (function_exists('app') && app()->bound(InstallationMarkerReader::class)) {
                $installation = app(InstallationMarkerReader::class)->findInstallation(
                    db: $conn,
                    installationId: $extScope->installationId,
                    lock: true,
                    restoreEpoch: $extScope->restoreEpoch,
                    stage: 'ready',
                );
                $release = $installation !== null && property_exists($installation, 'active_release')
                    ? $installation->active_release
                    : null;
                if (! is_string($release) || $release === '') {
                    throw new ExtensionException('forbidden', 403);
                }
                $activeRelease = $release;
            }

            self::check($extScope, $actor, $right);

            return $work($activeRelease);
        });
    }
}
