<?php

declare(strict_types=1);

namespace Chatom\Attachments\Exceptions;

use Chatom\Attachments\Enums\AttachmentsErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;
use Packman\Errors\Data\ErrorDescriptor;

/**
 * Raised when an upload is attempted against a channel whose space has the
 * 'attachments' feature turned off. A configuration/contract refusal rather than
 * a per-file rejection, so it is distinct from AttachmentTooLargeException and
 * MessageRejectedException; the renderer maps it to 422 (attachments.disabled).
 */
#[Api(since: '1.0')]
final class AttachmentsDisabledException extends ChatomException
{
    public static function forSpace(string $space): self
    {
        return new self(AttachmentsErrorCode::Disabled->value, AttachmentsErrorCode::Disabled->category(),
            'Attachments are disabled for this space.', ['space' => $space]);
    }

    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: AttachmentsErrorCode::Disabled,
            category: AttachmentsErrorCode::Disabled->problemCategory(),
            retryable: false,
            details: $this->context(),
        );
    }
}
