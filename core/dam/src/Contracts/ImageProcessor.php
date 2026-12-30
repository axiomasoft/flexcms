<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Contracts;

use FlexCMS\Dam\Data\ImageProbeResult;
use FlexCMS\Dam\Data\TransformedAsset;
use FlexCMS\Dam\Data\TransformSpec;

interface ImageProcessor
{
    public function probe(string $bytes): ImageProbeResult;

    /** @param resource $stream */
    public function transform(mixed $stream, TransformSpec $spec): TransformedAsset;
}
