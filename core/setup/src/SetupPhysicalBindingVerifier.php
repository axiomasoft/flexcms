<?php

declare(strict_types=1);

namespace Flex\Setup;

use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Exceptions\ScopeStale;
use Flex\Setup\Data\DeploymentOptions;
use Illuminate\Database\ConnectionInterface;

final readonly class SetupPhysicalBindingVerifier implements PhysicalBindingVerifier
{
    public function __construct(
        private DeploymentOptions $deployment,
    ) {}

    public function verify(PhysicalBinding $binding, TenantContext $context, ConnectionInterface $connection): void
    {
        if ($binding->mode !== 'open') {
            throw new ScopeStale('Physical binding is not open for installation.');
        }

        $database = $connection->getDatabaseName();
        if ($database === '') {
            throw new ScopeStale('Installation database connection has no database name.');
        }

        $topologyPath = $this->deployment->topologyPath;
        if ($topologyPath !== null) {
            if (! is_file($topologyPath) || ! is_readable($topologyPath)) {
                throw new ScopeStale('Configured installation topology is unavailable.');
            }
            $raw = file_get_contents($topologyPath);
            if (! is_string($raw)) {
                throw new ScopeStale('Installation topology file cannot be read.');
            }
            $topology = json_decode($raw, true);
            if (! is_array($topology)) {
                throw new ScopeStale('Installation topology file is invalid JSON.');
            }
            $expectedDb = $topology['appDatabase'] ?? null;
            if (is_string($expectedDb) && $expectedDb !== '' && $expectedDb !== $database) {
                throw new ScopeStale('Active database does not match installation topology.');
            }
        }
    }
}
