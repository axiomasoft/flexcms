<?php

declare(strict_types=1);

namespace Chatom\Attachments\Exceptions;

use Chatom\Attachments\Enums\AttachmentsErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;
use Packman\Errors\Data\ErrorDescriptor;

/**
 * Raised when an attachment exceeds the configured size limit. Carries both the
 * allowed and the actual size (in bytes) for the response (mapped to 413).
 */
#[Api(since: '1.0')]
final class AttachmentTooLargeException extends ChatomException
{
    public function __construct(
        private readonly int $maxBytes,
        private readonly int $actualBytes,
        string $message = '',
    ) {
        parent::__construct(
            AttachmentsErrorCode::TooLarge->value,
            AttachmentsErrorCode::TooLarge->category(),
            $message !== ''
                ? $message
                : "Attachment of {$actualBytes} bytes exceeds the limit of {$maxBytes} bytes.",
            ['max_bytes' => $maxBytes, 'actual_bytes' => $actualBytes],
        );
    }

    public function maxBytes(): int
    {
        return $this->maxBytes;
    }

    public function actualBytes(): int
    {
        return $this->actualBytes;
    }

    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: AttachmentsErrorCode::TooLarge,
            category: AttachmentsErrorCode::TooLarge->problemCategory(),
            retryable: false,
            details: $this->context(),
        );
    }
}
