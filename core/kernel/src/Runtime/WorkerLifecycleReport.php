<?php

declare(strict_types=1);

namespace Flex\Kernel\Runtime;

/**
 * Immutable summary of a worker state reset cycle (Octane / FrankenPHP / RoadRunner / Swoole).
 */
final readonly class WorkerLifecycleReport
{
    /**
     * @param  list<string>  $errors
     */
    public function __construct(
        public WorkerRuntimeKind $runtime,
        public string $phase,
        public int $resetCount,
        public float $durationMs,
        public array $errors = [],
    ) {}

    public function isClean(): bool
    {
        return $this->errors === [];
    }
}
