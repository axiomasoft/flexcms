<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Support;

use Chatom\Attachments\Exceptions\AttachmentTooLargeException;
use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;

/** The type allow-list and per-type size ceiling shared by upload and the send pipe. */
#[Internal]
final class AttachmentAllowance
{
    public static function assert(AttachmentSettings $settings, string $type, int $sizeBytes, Space $space): void
    {
        /** @var array<int, string> $allowed */
        $allowed = $settings->allowedTypesFor($space->settingValue('attachments.allowed_types'), $space->getId());

        if ($allowed !== [] && ! in_array($type, $allowed, strict: true)) {
            throw new MessageRejectedException(reason: RejectionCode::AttachmentTypeNotAllowed);
        }

        $maxBytes = $settings->maxSizeFor($space->settingValue('attachments.max_size'), $type, $space->getId());

        if ($maxBytes !== null && $sizeBytes > $maxBytes) {
            throw new AttachmentTooLargeException(maxBytes: $maxBytes, actualBytes: $sizeBytes);
        }
    }
}
