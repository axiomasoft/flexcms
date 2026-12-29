<?php

declare(strict_types=1);

namespace CoreX\Media\Data;

final readonly class ReplayReport
{
    /**
     * @param  list<string>  $replayedFileIds
     */
    public function __construct(
        public string $restoreEpoch,
        public int $tombstonesScanned,
        public int $externalImported,
        public int $filesReRevoked,
        public array $replayedFileIds,
    ) {}
}
