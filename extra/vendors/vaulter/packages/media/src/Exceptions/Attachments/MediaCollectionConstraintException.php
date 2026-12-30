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

/**
 * Thrown when an upload or attachment violates a collection's declared constraints
 * (unregistered strict collection, disallowed MIME type, file size cap, or file count limit).
 */
#[Api(since: '1.0')]
final class MediaCollectionConstraintException extends VaulterException implements ProblemException
{
    use ProvidesProblemDetails;

    private const int HTTP_STATUS = 422;

    private function __construct(
        string $message,
        private readonly MediaErrorCode $codeEnum,
        private readonly string $problem,
    ) {
        parent::__construct($message);
    }

    public static function invalidCollection(string $collection): self
    {
        return new self(
            message: sprintf('[Vaulter] Media collection [%s] is not registered on the target model.', $collection),
            codeEnum: MediaErrorCode::InvalidCollection,
            problem: 'media_invalid_collection',
        );
    }

    public static function mimeTypeNotAllowed(string $collection, string $mimeType): self
    {
        return new self(
            message: sprintf('[Vaulter] MIME type [%s] is not allowed in media collection [%s].', $mimeType, $collection),
            codeEnum: MediaErrorCode::MimeTypeNotAllowed,
            problem: 'media_mime_type_not_allowed',
        );
    }

    public static function fileTooLarge(string $collection, int $sizeBytes, int $maxBytes): self
    {
        return new self(
            message: sprintf('[Vaulter] File size (%d bytes) exceeds maximum (%d bytes) for media collection [%s].', $sizeBytes, $maxBytes, $collection),
            codeEnum: MediaErrorCode::FileTooLarge,
            problem: 'media_file_too_large',
        );
    }

    public static function collectionLimitExceeded(string $collection, int $limit): self
    {
        return new self(
            message: sprintf('[Vaulter] Media collection [%s] accepts at most %d file(s).', $collection, $limit),
            codeEnum: MediaErrorCode::CollectionLimitExceeded,
            problem: 'media_collection_limit_exceeded',
        );
    }

    #[Override]
    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: $this->codeEnum,
            category: ErrorCategory::Validation,
        );
    }

    public function problemCode(): string
    {
        return $this->problem;
    }

    public function httpStatus(): int
    {
        return self::HTTP_STATUS;
    }
}
