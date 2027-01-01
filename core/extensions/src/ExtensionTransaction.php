<?php

declare(strict_types=1);

namespace Flex\Extensions;

use Closure;
use Flex\Extensions\Enums\ExtensionAbility;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\System\Contracts\InstallationMarkerReader;
use Flex\System\Release\WriteBarrier;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;

/** Every mutation rechecks the requester after locking the installation and its restore epoch. */
final readonly class ExtensionTransaction
{
    public function __construct(
        private Access $access,
        private WriteBarrier $barrier,
        private InstallationMarkerReader $installations,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(ConnectionInterface, string, string): T  $work
     * @return T
     */
    public function run(ExecutionContext $scope, ?Principal $actor, ExtensionAbility $ability, Closure $work, ?ConnectionInterface $db = null): mixed
    {
        $this->barrier->assertWritable();
        $this->access->check($scope, $actor, $ability);
        $connection = $db ?? $this->connections->connection();

        return $connection->transaction(function () use ($scope, $actor, $ability, $work, $connection) {
            $installation = $this->installations->findInstallation(
                db: $connection,
                installationId: $scope->installationId,
                lock: true,
                restoreEpoch: $scope->restoreEpoch,
                stage: 'ready',
            );
            $release = $installation->active_release ?? null;
            if (! is_string($release) || $release === '') {
                throw new ExtensionException('forbidden', 403);
            }

            return $work($connection, $release, $this->access->check($scope, $actor, $ability));
        });
    }
}
