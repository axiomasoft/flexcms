<?php

declare(strict_types=1);

namespace Flex\Dam\Laravel;

use Flex\Dam\Data\UploadFile;
use Flex\Dam\Internal\Support\MediaOptions;
use Illuminate\Http\UploadedFile;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Captures the framework upload before it enters the scalar media command contract. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class UploadedFileSource
{
    public function __construct(private MediaOptions $options) {}

    public function fromFile(UploadedFile $file): UploadFile
    {
        $path = $file->getRealPath();
        $size = (int) $file->getSize();
        $limit = $this->options->maxUploadBytes;
        $bytes = $path !== false && $file->isValid() && $size > 0 && $size <= $limit
            ? file_get_contents($path, length: $limit + 1)
            : false;

        return new UploadFile(
            bytes: $bytes !== false && strlen($bytes) <= $limit ? $bytes : null,
            originalName: $file->getClientOriginalName(),
            valid: $file->isValid(),
            size: $size,
            mimeType: $file->getMimeType(),
        );
    }
}
