<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap\Data;

final readonly class SignedEnvelope
{
    public function __construct(
        public string $rawBytes,
        public int $httpStatus,
        public string $outcomeCode = 'ok',
    ) {}
}
