<?php

declare(strict_types=1);

namespace FlexCMS\System\Release\Data;

final readonly class ReleaseProgress
{
    /** @param list<array{phase: string, at: string, meta: array<string, mixed>}> $phases */
    public function __construct(
        public string $operationId,
        public string $installationId,
        public string $previousReleaseId,
        public string $targetReleaseId,
        public array $phases,
        public ?string $lastPhase,
        public PointerState $actualPointer,
        public bool $switched,
    ) {}
}
