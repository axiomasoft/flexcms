<?php

declare(strict_types=1);

namespace Vaulter\Media\Errors;

use Override;
use Packman\Attributes\Api;
use Packman\Errors\Contracts\ErrorCode;

/**
 * Canonical Packman error codes owned by `axiomasoft/vaulter-media`.
 */
#[Api(since: '1.0')]
enum MediaErrorCode: string implements ErrorCode
{
    case BlobUnavailable = 'media.blob_unavailable';
    case AttachmentNotFound = 'media.attachment_not_found';
    case CollectionLimitExceeded = 'media.collection_limit_exceeded';
    case MimeTypeNotAllowed = 'media.mime_type_not_allowed';
    case FileTooLarge = 'media.file_too_large';
    case InvalidCollection = 'media.invalid_collection';
    case InfectedContent = 'media.infected_content';
    case ConversionFailed = 'media.conversion_failed';

    #[Override]
    public function value(): string
    {
        return $this->value;
    }
}
