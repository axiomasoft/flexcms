<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

final readonly class ExpectedHead
{
    public function __construct(
        public ?int $generation,
    ) {}
}
