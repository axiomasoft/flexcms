<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

final readonly class GenerationRef
{
    public function __construct(
        public string $installationId,
        public string $siteId,
        public ?int $generation,
    ) {}

    public function label(): ?string
    {
        return $this->generation === null ? null : 'g'.$this->generation;
    }
}
