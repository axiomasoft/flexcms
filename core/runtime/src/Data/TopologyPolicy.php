<?php

declare(strict_types=1);

namespace Flex\Runtime\Data;

use Flex\Kernel\Runtime\RuntimeTopology;

/**
 * Immutable deployment policy derived from the global RuntimeTopology.
 */
final readonly class TopologyPolicy
{
    public function __construct(
        public RuntimeTopology $topology,
        public int $pmMaxRequests,
        public bool $octaneAllowed,
        public bool $strictBackendAffinity,
        public string $schedulerLockStore,
        public string $contextRequestBoundary,
        public string $problemRoutes,
    ) {}

    public static function forTopology(RuntimeTopology $topology): self
    {
        return new self(
            topology: $topology,
            pmMaxRequests: $topology->defaultPmMaxRequests(),
            octaneAllowed: $topology->allowsOctane(),
            strictBackendAffinity: $topology->defaultStrictBackendAffinity(),
            schedulerLockStore: $topology->defaultSchedulerLockStore(),
            contextRequestBoundary: match ($topology) {
                RuntimeTopology::Classic => 'conditional',
                RuntimeTopology::ModularBox => 'enabled',
                RuntimeTopology::Distributed => 'required',
            },
            problemRoutes: $topology->rendersAllRoutesAsProblem() ? 'all' : 'api_wire_only',
        );
    }

    /**
     * @return array{
     *     topology: string,
     *     pmMaxRequests: int,
     *     octaneAllowed: bool,
     *     strictBackendAffinity: bool,
     *     schedulerLockStore: string,
     *     contextRequestBoundary: string,
     *     problemRoutes: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'topology' => $this->topology->value,
            'pmMaxRequests' => $this->pmMaxRequests,
            'octaneAllowed' => $this->octaneAllowed,
            'strictBackendAffinity' => $this->strictBackendAffinity,
            'schedulerLockStore' => $this->schedulerLockStore,
            'contextRequestBoundary' => $this->contextRequestBoundary,
            'problemRoutes' => $this->problemRoutes,
        ];
    }
}
