<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Release\Data;

use FlexCMS\Delivery\Bootstrap\Data\VerifiedFallback;

final readonly class ReleaseReport
{
    /** @param list<string> $phases */
    public function __construct(
        public string $status,
        public string $operationId,
        public string $activeReleaseId,
        public bool $rolledBack,
        public CompatibilityReport $compatibility,
        public ?PauseEvidence $pause,
        public PointerState $pointer,
        public ?ProcessReport $processes,
        public ?ReadyEvidence $ready,
        public ?VerifiedFallback $fallback,
        public float $writePauseSeconds,
        public string $reasonCode,
        public array $phases,
    ) {}
}
