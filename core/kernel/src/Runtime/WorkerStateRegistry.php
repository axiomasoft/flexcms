<?php

declare(strict_types=1);

namespace Flex\Kernel\Runtime;

use Closure;
use Throwable;
use WeakMap;

/**
 * Central registry of Resettable services and flush callbacks executed at every
 * long-running worker cycle boundary.
 *
 * Guarantees:
 * - Deduplicates service registrations weakly via WeakMap so scoped/ephemeral
 *   instances can be garbage-collected and never leak across worker cycles.
 * - Runs all registered resetters in deterministic registration order.
 * - Isolates exceptions per resetter so a single failure never prevents subsequent
 *   tenant/request state from being cleared.
 */
final class WorkerStateRegistry
{
    /** @var WeakMap<Resettable, string> */
    private WeakMap $services;

    /** @var list<array{name: string, callback: Closure(): void}> */
    private array $callbacks = [];

    public function __construct()
    {
        $this->services = new WeakMap;
    }

    public function register(Resettable $service, ?string $name = null): self
    {
        $this->services[$service] ??= $name ?? $service::class;

        return $this;
    }

    /**
     * @param  Closure(): void  $callback
     */
    public function registerCallback(string $name, Closure $callback): self
    {
        $this->callbacks[] = [
            'name' => $name,
            'callback' => $callback,
        ];

        return $this;
    }

    public function unregister(Resettable $service): void
    {
        unset($this->services[$service]);
    }

    public function count(): int
    {
        return count($this->services) + count($this->callbacks);
    }

    /**
     * @return list<string>
     */
    public function registeredNames(): array
    {
        $names = [];
        foreach ($this->services as $name) {
            $names[] = $name;
        }
        foreach ($this->callbacks as $entry) {
            $names[] = $entry['name'];
        }

        return $names;
    }

    public function resetAll(string $phase = 'cycle_end', ?WorkerRuntimeKind $runtime = null): WorkerLifecycleReport
    {
        $startedNs = hrtime(true);
        $resetCount = 0;
        $errors = [];

        foreach ($this->services as $service => $name) {
            try {
                $service->reset();
                $resetCount++;
            } catch (Throwable $e) {
                $errors[] = $name.': '.$e->getMessage();
            }
        }

        foreach ($this->callbacks as $entry) {
            try {
                ($entry['callback'])();
                $resetCount++;
            } catch (Throwable $e) {
                $errors[] = $entry['name'].': '.$e->getMessage();
            }
        }

        $elapsedMs = (hrtime(true) - $startedNs) / 1_000_000;

        return new WorkerLifecycleReport(
            runtime: $runtime ?? WorkerRuntimeKind::detect(),
            phase: $phase,
            resetCount: $resetCount,
            durationMs: round($elapsedMs, 4),
            errors: $errors,
        );
    }
}
