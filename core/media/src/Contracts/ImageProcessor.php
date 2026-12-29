<?php

declare(strict_types=1);

namespace CoreX\Media\Contracts;

use CoreX\Media\Data\ImageProbeResult;
use CoreX\Media\Data\TransformedAsset;
use CoreX\Media\Data\TransformSpec;

interface ImageProcessor
{
    public function probe(string $bytes): ImageProbeResult;

    /** @param resource $stream */
    public function transform(mixed $stream, TransformSpec $spec): TransformedAsset;
}
