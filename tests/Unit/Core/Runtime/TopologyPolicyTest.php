<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Runtime;

use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Runtime\Bootstrap\AppBootstrap;
use Flex\Runtime\Data\TopologyPolicy;
use PHPUnit\Framework\TestCase;

final class TopologyPolicyTest extends TestCase
{
    public function test_topology_policy_dto_matches_array_projection(): void
    {
        foreach (RuntimeTopology::cases() as $topology) {
            $dto = AppBootstrap::topologyPolicy($topology);
            self::assertInstanceOf(TopologyPolicy::class, $dto);
            self::assertSame($topology, $dto->topology);
            self::assertSame(AppBootstrap::policyFor($topology), $dto->toArray());
        }

        self::assertTrue(AppBootstrap::topologyPolicy(RuntimeTopology::Classic)->octaneAllowed);
        self::assertFalse(AppBootstrap::topologyPolicy(RuntimeTopology::ModularBox)->octaneAllowed);
        self::assertSame('enabled', AppBootstrap::topologyPolicy(RuntimeTopology::ModularBox)->contextRequestBoundary);
        self::assertSame([RuntimeTopology::Classic, RuntimeTopology::ModularBox], RuntimeTopology::cases());
    }
}
