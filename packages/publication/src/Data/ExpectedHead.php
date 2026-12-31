<?php

declare(strict_types=1);

namespace Flex\Publication\Data;

final readonly class ExpectedHead
{
    public ?int $releaseNo;

    public ?int $generation;

    public function __construct(
        ?int $releaseNo = null,
    ) {
        $this->releaseNo = $releaseNo;
        $this->generation = $releaseNo;
    }
}
