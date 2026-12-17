<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust\Data;

final readonly class PolicyDecision
{
    public function __construct(
        public bool $allowed,
        public string $code,
        public string $reason,
    ) {}
}
