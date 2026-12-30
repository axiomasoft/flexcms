<?php

declare(strict_types=1);

namespace Vaulter\Media\Conversions;

use InvalidArgumentException;
use Packman\Attributes\Api;
use Vaulter\Media\Contracts\Conversions\ConversionDriver;

/**
 * Binary output produced by a {@see ConversionDriver}.
 * Caller owns closing the stream via {@see close()}.
 */
#[Api(since: '1.0')]
final readonly class ConvertedOutput
{
    /** @param resource $stream */
    public function __construct(
        public mixed $stream,
        public string $mimeType,
        public ?int $width,
        public ?int $height,
    ) {
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new InvalidArgumentException('ConvertedOutput requires an open readable stream resource.');
        }

        if ($mimeType === '') {
            throw new InvalidArgumentException('ConvertedOutput requires a non-empty MIME type.');
        }
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }
}
