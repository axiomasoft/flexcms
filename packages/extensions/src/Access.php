<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use Closure;
use CoreX\Access\Contracts\AccessChecker;
use CoreX\Context\Contracts\Principal;
use FlexCMS\Extensions\Exceptions\ExtensionException;
use FlexCMS\Extensions\Internal\ExtensionScope;
use FlexCMS\Site\Models\StaffUser;
use FlexCMS\System\Contracts\InstallationMarkerReader;
use FlexCMS\System\Release\WriteBarrier;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

final class Access
{
    public static function check(object $scope, ?object $actor, string $right): string
    {
        $resolved = $actor;
        if ($resolved === null && function_exists('app') && app()->bound(Guard::class)) {
            $user = app(Guard::class)->user();
            $resolved = is_object($user) ? $user : null;
        }

        $extScope = ExtensionScope::from($scope);
        if ($extScope->installationId === '' || $extScope->siteId === '') {
            throw new ExtensionException('forbidden', 403);
        }

        if ($resolved instanceof Principal) {
            $checker = function_exists('app') && app()->bound(AccessChecker::class)
                ? app(AccessChecker::class)
                : null;
            if (! $checker instanceof AccessChecker) {
                throw new ExtensionException('forbidden', 403);
            }
            $normalized = str_starts_with($right, 'extensions.') ? $right : 'extensions.'.$right;
            if (! $checker->allowed($resolved, ExtensionsModule::ENTITY_KEY, $normalized)
                && ! $checker->allowed($resolved, ExtensionsModule::ENTITY_KEY, $right)
                && ! $checker->allowed($resolved, 'sit.node', $right)) {
                throw new ExtensionException('forbidden', 403);
            }

            return $resolved->principalId();
        }

        if ($resolved instanceof StaffUser && $resolved->is_active && $resolved->revoked_at === null) {
            $key = $resolved->getKey();
            if (is_string($key) && $key !== '') {
                return $key;
            }
        }

        throw new ExtensionException('forbidden', 403);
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
