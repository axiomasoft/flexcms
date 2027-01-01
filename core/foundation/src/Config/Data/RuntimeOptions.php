<?php

declare(strict_types=1);

namespace Flex\Foundation\Config\Data;

use Flex\Kernel\Runtime\RuntimeTopology;

/** Process policy shared by transport, messaging and runtime providers. */
final readonly class RuntimeOptions
{
    /**
     * @param  list<string>  $pinnedConfigFalse
     * @param  list<string>  $apcuAllowedPrefixes
     * @param  list<string>  $queueNames
     * @param  list<string>|null  $cells
     * @param  array<string, string>|null  $roleToCellMap
     */
    public function __construct(
        public RuntimeTopology $topology,
        public string $problemTypePrefix,
        public bool $emitLegacyV1Code,
        public ?string $serviceId,
        public ?string $secretsDir,
        public ?string $fpmRequestTmpDir,
        public ?string $readinessConnection,
        public string $readinessSchema,
        public array $pinnedConfigFalse,
        public array $apcuAllowedPrefixes,
        public array $queueNames,
        public ?array $cells,
        public ?string $controlPlaneCell,
        public ?array $roleToCellMap,
        public int $pmMaxRequests,
        public bool $strictBackendAffinity,
        public string $schedulerLockStore,
    ) {}
}
