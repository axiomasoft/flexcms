<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery\Data;

final readonly class ClosedRoute
{
    public function __construct(
        public string $accountId,
        public string $deploymentId,
        public string $previousBindingId,
        public int $previousBindingGeneration,
        public string $previousAccountIncarnation,
        public string $previousRestoreEpoch,
        public int $closingRevision,
        public int $closedRevision,
        public int $unresolvedTickets,
    ) {}
}
