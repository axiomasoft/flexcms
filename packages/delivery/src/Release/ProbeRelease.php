<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Release;

use FlexCMS\Delivery\Release\Data\CompatibilityReport;
use FlexCMS\Delivery\Release\Data\PointerState;
use FlexCMS\Delivery\Release\Data\ProcessReport;
use FlexCMS\Delivery\Release\Data\ReadyEvidence;

final readonly class ProbeRelease
{
    /**
     * Executes closed read-only readiness probes (schema version, code version, routes, API, panel, assets, orders).
     * Never places a new order or sends external notifications.
     *
     * @param  callable(PointerState, CompatibilityReport): array<string, bool>  $probeRunner
     */
    public function verify(
        PointerState $pointer,
        CompatibilityReport $compat,
        ProcessReport $processes,
        callable $probeRunner,
    ): ReadyEvidence {
        if (! $processes->refreshed) {
            return new ReadyEvidence(
                ready: false,
                releaseId: $pointer->releaseId,
                schemaVersion: $compat->targetSchemaVersion,
                pointer: $pointer,
                processes: $processes,
                probes: ['processes' => false],
                reasonCode: $processes->reasonCode,
            );
        }

        $probes = $probeRunner($pointer, $compat);
        if ($probes === []) {
            return new ReadyEvidence(
                ready: false,
                releaseId: $pointer->releaseId,
                schemaVersion: $compat->targetSchemaVersion,
                pointer: $pointer,
                processes: $processes,
                probes: [],
                reasonCode: 'empty_probes',
            );
        }

        foreach ($probes as $name => $passed) {
            if ($passed !== true) {
                return new ReadyEvidence(
                    ready: false,
                    releaseId: $pointer->releaseId,
                    schemaVersion: $compat->targetSchemaVersion,
                    pointer: $pointer,
                    processes: $processes,
                    probes: $probes,
                    reasonCode: 'probe_failed_'.$name,
                );
            }
        }

        return new ReadyEvidence(
            ready: true,
            releaseId: $pointer->releaseId,
            schemaVersion: $compat->targetSchemaVersion,
            pointer: $pointer,
            processes: $processes,
            probes: $probes,
            reasonCode: 'ready',
        );
    }
}
