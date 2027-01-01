<?php

declare(strict_types=1);

namespace Flex\Publication\Data;

readonly class ReleaseRef
{
    public ?int $generation;

    public function __construct(
        public string $installationId,
        public string $siteId,
        public ?int $releaseNo,
        public ?string $manifestHash = null,
    ) {
        $this->generation = $releaseNo;
    }

    public function label(): ?string
    {
        return $this->releaseNo === null ? null : 'r'.$this->releaseNo;
    }
}
