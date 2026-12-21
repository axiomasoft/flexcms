<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap\Data;

final readonly class ActivationLookup
{
    public function __construct(
        public bool $found,
        public int $httpStatus,
        public string $outcomeCode,
        public ?SignedEnvelope $envelope = null,
    ) {}
}
