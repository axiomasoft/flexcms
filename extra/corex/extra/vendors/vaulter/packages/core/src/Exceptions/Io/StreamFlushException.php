<?php

declare(strict_types=1);

namespace Vaulter\Exceptions\Io;

use Override;
use Packman\Attributes\Api;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;
use Vaulter\Errors\VaulterErrorCode;
use Vaulter\Exceptions\Concerns\ProvidesProblemDetails;
use Vaulter\Exceptions\Contracts\ProblemException;
use Vaulter\Exceptions\VaulterException;

/**
 * Raised when flushing, closing, writing, or copying a file or stream fails.
 */
#[Api(since: '1.0')]
final class StreamFlushException extends VaulterException implements ProblemException
{
    use ProvidesProblemDetails;

    public static function forWrite(string $target): self
    {
        return new self(sprintf('[Vaulter] Failed to flush or write stream target [%s].', $target));
    }

    #[Override]
    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(code: VaulterErrorCode::StreamFlushFailed, category: ErrorCategory::Internal);
    }

    public function problemCode(): string
    {
        return 'internal_error';
    }

    public function httpStatus(): int
    {
        return 500;
    }
}
