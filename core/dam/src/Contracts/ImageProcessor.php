<?php

declare(strict_types=1);

namespace Flex\Dam\Contracts;

use Flex\Dam\Data\ImageProbeResult;
use Flex\Dam\Data\TransformedAsset;
use Flex\Dam\Data\TransformSpec;

interface ImageProcessor
{
    public function probe(string $bytes): ImageProbeResult;

    /** @param resource $stream */
    public function transform(mixed $stream, TransformSpec $spec): TransformedAsset;
}
