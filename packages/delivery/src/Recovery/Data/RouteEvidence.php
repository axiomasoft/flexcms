<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery\Data;

final readonly class RouteEvidence
{
    /** @param list<string> $usedEpochs */
    public function __construct(
        public string $accountId,
        public string $deploymentId,
        public string $bindingId,
        public int $bindingGeneration,
        public string $accountIncarnation,
        public string $restoreEpoch,
        public int $controlRevision,
        public string $mode,
        public array $usedEpochs,
    ) {}
}
