<?php

declare(strict_types=1);

namespace Vaulter\Media\Exceptions\Attachments;

use Override;
use Packman\Attributes\Api;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;
use Throwable;
use Vaulter\Exceptions\Concerns\ProvidesProblemDetails;
use Vaulter\Exceptions\Contracts\ProblemException;
use Vaulter\Exceptions\VaulterException;
use Vaulter\Media\Errors\MediaErrorCode;

/**
 * Thrown when generating a derived media conversion fails (unsupported format, image-bomb limit, or driver error).
 */
#[Api(since: '1.0')]
final class MediaConversionException extends VaulterException implements ProblemException
{
    use ProvidesProblemDetails;

    private const string PROBLEM_CODE = 'media_conversion_failed';

    private const int HTTP_STATUS = 422;

    public static function failed(string $conversion, string $reason, ?Throwable $previous = null): self
    {
        return new self(
            message: sprintf('[Vaulter] Media conversion [%s] failed: %s', $conversion, $reason),
            previous: $previous,
        );
    }

    #[Override]
    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: MediaErrorCode::ConversionFailed,
            category: ErrorCategory::Validation,
        );
    }

    public function problemCode(): string
    {
        return self::PROBLEM_CODE;
    }

    public function httpStatus(): int
    {
        return self::HTTP_STATUS;
    }
}
