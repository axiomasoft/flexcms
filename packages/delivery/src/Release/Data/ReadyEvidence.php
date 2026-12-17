<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Release\Data;

final readonly class ReadyEvidence
{
    /** @param array<string, bool> $probes */
    public function __construct(
        public bool $ready,
        public string $releaseId,
        public int $schemaVersion,
        public PointerState $pointer,
        public ProcessReport $processes,
        public array $probes,
        public string $reasonCode = 'ready',
    ) {}
}
