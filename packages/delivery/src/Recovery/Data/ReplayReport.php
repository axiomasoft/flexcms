<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery\Data;

final readonly class ReplayReport
{
    /**
     * @param  list<string>  $replayedChangeIds
     * @param  list<string>  $pendingIntents
     */
    public function __construct(
        public bool $complete,
        public string $reasonCode,
        public int $fromPosition,
        public int $toPosition,
        public string $finalDigest,
        public array $replayedChangeIds,
        public array $pendingIntents,
        public int $ownerMutations,
    ) {}
}
