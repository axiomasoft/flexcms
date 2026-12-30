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
use Vaulter\Media\Errors\MediaErrorCode;
use Vaulter\Support\Identity;

/**
 * Thrown when a requested media attachment (or tenant-scoped blob for zero-copy attach) cannot be found.
 */
#[Api(since: '1.0')]
final class AttachmentNotFoundException extends VaulterException implements ProblemException
{
    use ProvidesProblemDetails;

    private const string PROBLEM_CODE = 'media_attachment_not_found';

    private const int HTTP_STATUS = 404;

    public static function forId(int|string $id): self
    {
        return new self('[Vaulter] Media attachment ['.Identity::stringify($id).'] was not found.');
    }

    public static function forBlob(int|string $blobId): self
    {
        return new self('[Vaulter] Blob ['.Identity::stringify($blobId).'] is unavailable or outside the current tenant scope.');
    }

    #[Override]
    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: MediaErrorCode::AttachmentNotFound,
            category: ErrorCategory::NotFound,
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
