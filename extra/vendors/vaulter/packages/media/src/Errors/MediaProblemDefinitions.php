<?php

declare(strict_types=1);

namespace Vaulter\Media\Errors;

use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Errors\Contracts\ProblemDefinitionProvider;
use Packman\Errors\Data\ProblemDefinition;
use Packman\Errors\Enums\ErrorCategory;

/**
 * Registers RFC 9457 problem definitions for all `axiomasoft/vaulter-media` error codes.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class MediaProblemDefinitions implements ProblemDefinitionProvider
{
    private const string URN_PREFIX = 'urn:packman:problem:';

    /** @return iterable<ProblemDefinition> */
    #[Override]
    public function definitions(): iterable
    {
        yield new ProblemDefinition(
            code: MediaErrorCode::BlobUnavailable,
            type: self::URN_PREFIX.MediaErrorCode::BlobUnavailable->value,
            defaultStatus: 409,
            title: 'Blob bytes are unavailable',
            retryable: true,
            category: ErrorCategory::Conflict,
            detailKeys: [],
        );

        yield new ProblemDefinition(
            code: MediaErrorCode::AttachmentNotFound,
            type: self::URN_PREFIX.MediaErrorCode::AttachmentNotFound->value,
            defaultStatus: 404,
            title: 'Media attachment not found',
            retryable: false,
            category: ErrorCategory::NotFound,
            detailKeys: ['attachment_id'],
        );

        yield new ProblemDefinition(
            code: MediaErrorCode::CollectionLimitExceeded,
            type: self::URN_PREFIX.MediaErrorCode::CollectionLimitExceeded->value,
            defaultStatus: 422,
            title: 'Media collection file limit exceeded',
            retryable: false,
            category: ErrorCategory::Validation,
            detailKeys: ['collection', 'limit'],
        );

        yield new ProblemDefinition(
            code: MediaErrorCode::MimeTypeNotAllowed,
            type: self::URN_PREFIX.MediaErrorCode::MimeTypeNotAllowed->value,
            defaultStatus: 422,
            title: 'Media MIME type is not allowed',
            retryable: false,
            category: ErrorCategory::Validation,
            detailKeys: ['collection', 'mime_type'],
        );

        yield new ProblemDefinition(
            code: MediaErrorCode::FileTooLarge,
            type: self::URN_PREFIX.MediaErrorCode::FileTooLarge->value,
            defaultStatus: 422,
            title: 'Media file exceeds maximum allowed size',
            retryable: false,
            category: ErrorCategory::Validation,
            detailKeys: ['collection', 'size_bytes', 'max_bytes'],
        );

        yield new ProblemDefinition(
            code: MediaErrorCode::InvalidCollection,
            type: self::URN_PREFIX.MediaErrorCode::InvalidCollection->value,
            defaultStatus: 422,
            title: 'Media collection is not registered',
            retryable: false,
            category: ErrorCategory::Validation,
            detailKeys: ['collection'],
        );

        yield new ProblemDefinition(
            code: MediaErrorCode::InfectedContent,
            type: self::URN_PREFIX.MediaErrorCode::InfectedContent->value,
            defaultStatus: 422,
            title: 'Media content failed security scanning',
            retryable: false,
            category: ErrorCategory::Validation,
            detailKeys: ['reason'],
        );

        yield new ProblemDefinition(
            code: MediaErrorCode::ConversionFailed,
            type: self::URN_PREFIX.MediaErrorCode::ConversionFailed->value,
            defaultStatus: 422,
            title: 'Media conversion failed',
            retryable: false,
            category: ErrorCategory::Validation,
            detailKeys: ['conversion'],
        );
    }
}
