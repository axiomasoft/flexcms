<?php

declare(strict_types=1);

namespace Chatom\Messages\Enums;

use Chatom\Messages\Contracts\RejectionReason;
use Packman\Attributes\Api;

/**
 * The core rejection reasons. The values are frozen machine strings of the message_rejected problem; the file
 * reasons belong to core because message files are core vocabulary (the attachments module provides them).
 */
#[Api(since: '1.0')]
enum RejectionCode: string implements RejectionReason
{
    case Muted = 'muted';
    case NotAllowed = 'not_allowed';
    case EmptyMessage = 'empty_message';
    case ReplyToInvalid = 'reply_to_invalid';
    case ThreadsDisabled = 'threads_disabled';
    case ParentInvalid = 'parent_invalid';
    case BlockedContent = 'blocked_content';
    case MessageTooLong = 'message_too_long';
    case ContentInvalid = 'content_invalid';
    case PurgeBlocked = 'purge_blocked';
    case TooManyLinks = 'too_many_links';
    case TooManyMentions = 'too_many_mentions';
    case AttachmentPurgeBlocked = 'attachment_purge_blocked';
    case AttachmentStoreNotSecure = 'attachment_store_not_secure';
    case AttachmentTypeNotAllowed = 'attachment_type_not_allowed';
    case AttachmentOwnerRequired = 'attachment_owner_required';
    case AttachmentStorageNotAddressable = 'attachment_storage_not_addressable';
    case AttachmentUploadInTransaction = 'attachment_upload_in_transaction';
    case AttachmentUploadExpired = 'attachment_upload_expired';
    case AttachmentMimeSpoofed = 'attachment_mime_spoofed';
    case AttachmentStorageKeyInvalid = 'attachment_storage_key_invalid';
    case AttachmentLocatorInvalid = 'attachment_locator_invalid';
    case AttachmentDeleteFailed = 'attachment_delete_failed';
    case AttachmentNotValidated = 'attachment_not_validated';
    case MediaProbeFailed = 'media_probe_failed';

    public function code(): string
    {
        return $this->value;
    }
}
