<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery\Data;

final readonly class RecoveryReport
{
    /** @param list<array{action: string, expectedRevision: int, returnedRevision: int, mode: string}> $controlTransitions */
    public function __construct(
        public string $decision,
        public bool $trafficAllowed,
        public string $operationId,
        public RestoredCheckpoint $restored,
        public ?ClosedRoute $closedRoute,
        public ?EpochReservation $reservation,
        public ?InstallationMarkerData $marker,
        public ?ReplayReport $replay,
        public ?RouteEvidence $route,
        public ?OutcomeReport $outcomes,
        public array $controlTransitions,
        public float $rtoSeconds,
        public int $rpoWalBytes,
        public string $reasonCode,
    ) {}
}
