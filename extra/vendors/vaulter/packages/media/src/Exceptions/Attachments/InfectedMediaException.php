<?php

declare(strict_types=1);

namespace Vaulter\Media\Exceptions\Attachments;

use Override;
use Packman\Attributes\Api;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;
use Vaulter\Exceptions\Concerns\ProvidesProblemDetails;
use Vaulter\Exceptions\Contracts\ProblemException;
use Vaulter\Exceptions\VaulterException;
use Vaulter\Media\Contracts\Cas\ContentScanner;
use Vaulter\Media\Errors\MediaErrorCode;

/**
 * Thrown when a staged media upload is rejected by the configured {@see ContentScanner}.
 */
#[Api(since: '1.0')]
final class InfectedMediaException extends VaulterException implements ProblemException
{
    use ProvidesProblemDetails;

    private const string PROBLEM_CODE = 'media_infected_content';

    private const int HTTP_STATUS = 422;

    public static function rejected(?string $reason = null): self
    {
        $suffix = $reason !== null && $reason !== '' ? ' ('.$reason.')' : '';

        return new self('[Vaulter] Uploaded media failed content security scanning'.$suffix.'.');
    }

    #[Override]
    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: MediaErrorCode::InfectedContent,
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
