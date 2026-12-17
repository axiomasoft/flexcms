<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery\Data;

final readonly class EpochReservation
{
    public function __construct(
        public string $operationId,
        public string $installationId,
        public string $accountId,
        public string $deploymentId,
        public string $bindingId,
        public int $bindingGeneration,
        public string $accountIncarnation,
        public string $restoreEpoch,
        public int $requiredRestrictionPosition,
    ) {}
}
