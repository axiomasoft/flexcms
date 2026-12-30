<?php

declare(strict_types=1);

namespace FlexCMS\Trust\Verify\Data;

final readonly class SequenceFloor
{
    public function __construct(
        public string $stream,
        public int $maxSequence,
        public string $lastDigest,
    ) {}
}
