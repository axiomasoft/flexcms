<?php

declare(strict_types=1);

namespace Flex\Runtime\Worker;

use Flex\Foundation\Context\ExecutionContextRunner;
use Flex\Kernel\Runtime\WorkerLifecycleReport;
use Flex\Kernel\Runtime\WorkerRuntimeKind;
use Flex\Kernel\Runtime\WorkerStateRegistry;
use Flex\Runtime\ConnectionHygiene;
use Flex\Runtime\Fpm\FpmChildHygieneGuard;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\Container as ContainerContract;

/**
 * Runtime-agnostic worker cycle orchestrator for Octane, FrankenPHP
 * (`frankenphp_handle_request`), RoadRunner (`PSR7Worker`), Swoole, and custom daemons.
 */
final readonly class WorkerLifecycleManager
{
    public function __construct(
        private WorkerStateRegistry $stateRegistry,
        private ?ConnectionHygiene $connectionHygiene = null,
        private ?FpmChildHygieneGuard $hygieneGuard = null,
    ) {}

    public function beginCycle(?ContainerContract $container = null, string $phase = 'cycle_begin'): WorkerLifecycleReport
    {
        $target = $container ?? Container::getInstance();
        $report = $this->resetContainerState($target, $phase);
        $this->hygieneGuard?->beginRequest();

        return $report;
    }

    public function endCycle(
        ?ContainerContract $container = null,
        bool $resetConnections = false,
        string $phase = 'cycle_end',
    ): WorkerLifecycleReport {
        $target = $container ?? Container::getInstance();
        $report = $this->resetContainerState($target, $phase);

        if ($this->hygieneGuard instanceof FpmChildHygieneGuard) {
            $this->hygieneGuard->resetFrameworkState($target);
            $this->hygieneGuard->cleanupRequestArtifactsOnly();
        } elseif ($target instanceof Container) {
            $target->forgetScopedInstances();
        }

        if ($resetConnections && $this->connectionHygiene instanceof ConnectionHygiene) {
            $this->connectionHygiene->resetAll();
        }

        return $report;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function runCycle(
        callable $work,
        ?ContainerContract $container = null,
        bool $resetConnections = false,
    ): mixed {
        $this->beginCycle($container);

        try {
            return $work();
        } finally {
            $this->endCycle($container, $resetConnections);
        }
    }

    public function runtimeKind(): WorkerRuntimeKind
    {
        return WorkerRuntimeKind::detect(
            Container::getInstance()->bound('Laravel\\Octane\\Octane'),
        );
    }

    private function resetContainerState(ContainerContract $container, string $phase): WorkerLifecycleReport
    {
        $startedNs = hrtime(true);
        $resetCount = 0;
        $errors = [];

        if ($container->bound(ExecutionContextRunner::class)) {
            $container->make(ExecutionContextRunner::class)->resetForOctane();
            $resetCount++;
        }

        $subReport = $this->stateRegistry->resetAll($phase, $this->runtimeKind());
        $resetCount += $subReport->resetCount;
        array_push($errors, ...$subReport->errors);

        $elapsedMs = (hrtime(true) - $startedNs) / 1_000_000;

        return new WorkerLifecycleReport(
            runtime: $this->runtimeKind(),
            phase: $phase,
            resetCount: $resetCount,
            durationMs: round($elapsedMs, 4),
            errors: $errors,
        );
    }
}
