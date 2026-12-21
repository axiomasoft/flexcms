<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery\Data;

final readonly class OutcomeReport
{
    /**
     * @param  list<string>  $localOrderIds
     * @param  list<string>  $externalOrderIds
     * @param  list<array<string, mixed>>  $reconciliations
     */
    public function __construct(
        public bool $reconciled,
        public string $reasonCode,
        public string $profile,
        public array $localOrderIds,
        public array $externalOrderIds,
        public int $externalEffects,
        public int $missingOrders,
        public int $replayedPosts,
        public array $reconciliations = [],
    ) {}
}
