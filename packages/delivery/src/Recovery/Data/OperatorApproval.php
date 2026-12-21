<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery\Data;

final readonly class OperatorApproval
{
    /** @param array<string, bool> $businessProbes */
    public function __construct(
        public bool $approved,
        public string $operatorId,
        public float $operatorWaitSeconds,
        public bool $previousOwnerRetired,
        public array $businessProbes = [],
        public string $note = '',
    ) {}
}
