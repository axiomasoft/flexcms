<?php

declare(strict_types=1);

namespace Flex\Foundation\Context\Laravel;

use Flex\Foundation\Context\ExecutionContextRunner;
use Flex\Kernel\Runtime\WorkerLifecycleReport;
use Flex\Kernel\Runtime\WorkerRuntimeKind;
use Flex\Kernel\Runtime\WorkerStateRegistry;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\Container as ContainerContract;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Unified Laravel Octane lifecycle subscriber clearing ExecutionContext,
 * WorkerStateRegistry services, resolved auth/session state, and scoped
 * container instances across every Octane worker boundary.
 *
 * Works cleanly with or without `laravel/octane` installed (event names are
 * subscribed as strings) and never captures a boot-time `$app` instance.
 */
final class OctaneLifecycleSubscriber
{
    /** @var list<string> */
    public const array OCTANE_EVENTS = [
        'Laravel\\Octane\\Events\\RequestReceived',
        'Laravel\\Octane\\Events\\RequestTerminated',
        'Laravel\\Octane\\Events\\TaskReceived',
        'Laravel\\Octane\\Events\\TaskTerminated',
        'Laravel\\Octane\\Events\\TickReceived',
        'Laravel\\Octane\\Events\\TickTerminated',
        'Laravel\\Octane\\Events\\OperationTerminated',
        'Laravel\\Octane\\Events\\WorkerErrorOccurred',
        'Laravel\\Octane\\Events\\WorkerStopping',
    ];

    public function subscribe(Dispatcher $events): void
    {
        foreach (self::OCTANE_EVENTS as $eventClass) {
            $events->listen($eventClass, $this->handleLifecycleEvent(...));
        }
    }

    public function handleLifecycleEvent(object|string|null $event = null): WorkerLifecycleReport
    {
        $startedNs = hrtime(true);
        $phase = is_object($event) ? $event::class : (is_string($event) && $event !== '' ? $event : 'octane_boundary');

        $container = $this->resolveActiveContainer($event);
        $baseApp = $this->resolveBaseContainer($event);

        $seenRunners = [];
        $seenRegistries = [];
        $resetCount = 0;
        $errors = [];

        $targets = [$container];
        if ($baseApp instanceof ContainerContract && $baseApp !== $container) {
            $targets[] = $baseApp;
        }

        foreach ($targets as $target) {
            if ($target->bound(ExecutionContextRunner::class)) {
                $runner = $target->make(ExecutionContextRunner::class);
                $runnerId = spl_object_id($runner);
                if (! isset($seenRunners[$runnerId])) {
                    $seenRunners[$runnerId] = true;
                    $runner->resetForOctane();
                    $resetCount++;
                }
            }

            if ($target->bound(WorkerStateRegistry::class)) {
                $registry = $target->make(WorkerStateRegistry::class);
                $registryId = spl_object_id($registry);
                if (! isset($seenRegistries[$registryId])) {
                    $seenRegistries[$registryId] = true;
                    $subReport = $registry->resetAll($phase, WorkerRuntimeKind::Octane);
                    $resetCount += $subReport->resetCount;
                    array_push($errors, ...$subReport->errors);
                }
            }

            $this->resetResolvedFrameworkState($target);

            if ($target instanceof Container) {
                $target->forgetScopedInstances();
            }
        }

        $elapsedMs = (hrtime(true) - $startedNs) / 1_000_000;

        return new WorkerLifecycleReport(
            runtime: WorkerRuntimeKind::Octane,
            phase: $phase,
            resetCount: $resetCount,
            durationMs: round($elapsedMs, 4),
            errors: $errors,
        );
    }

    private function resolveActiveContainer(object|string|null $event): ContainerContract
    {
        if (is_object($event) && property_exists($event, 'sandbox') && $event->sandbox instanceof ContainerContract) {
            return $event->sandbox;
        }

        return Container::getInstance();
    }

    private function resolveBaseContainer(object|string|null $event): ?ContainerContract
    {
        if (is_object($event) && property_exists($event, 'app') && $event->app instanceof ContainerContract) {
            return $event->app;
        }

        return null;
    }

    private function resetResolvedFrameworkState(ContainerContract $container): void
    {
        if ($container->resolved('auth')) {
            $auth = $container->make('auth');
            if (is_object($auth) && method_exists($auth, 'forgetGuards')) {
                $auth->forgetGuards();
            }
        }

        if ($container->resolved('session')) {
            $session = $container->make('session');
            if (is_object($session) && method_exists($session, 'getDrivers')) {
                $drivers = $session->getDrivers();
                if (is_iterable($drivers)) {
                    foreach ($drivers as $driver) {
                        if (! is_object($driver)) {
                            continue;
                        }
                        if (method_exists($driver, 'flush')) {
                            $driver->flush();
                        }
                        if (method_exists($driver, 'setId')) {
                            $driver->setId(null);
                        }
                        if (method_exists($driver, 'setExists')) {
                            $driver->setExists(false);
                        }
                    }
                }
            }
            if (is_object($session) && method_exists($session, 'forgetDrivers')) {
                $session->forgetDrivers();
            }
        }
    }
}
