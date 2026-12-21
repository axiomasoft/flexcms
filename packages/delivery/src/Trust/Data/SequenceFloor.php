<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust\Data;

final readonly class SequenceFloor
{
    public function __construct(
        public string $stream,
        public int $maxSequence,
        public string $lastDigest,
    ) {}
}
