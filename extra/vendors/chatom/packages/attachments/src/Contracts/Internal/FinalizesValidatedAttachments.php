<?php

declare(strict_types=1);

namespace Chatom\Attachments\Contracts\Internal;

use Chatom\Actors\Contracts\Actor;
use Chatom\Attachments\Data\AttachmentData;
use Packman\Attributes\Internal;

/** Finalize only server-validated uploads owned by the sending actor and channel. */
#[Internal]
interface FinalizesValidatedAttachments extends AttachmentStoreRepository
{
    /** @param array<int, AttachmentData> $attachments */
    public function finalizeForMessage(
        string $messageId,
        array $attachments,
        Actor $actor,
        string $channelId,
        ?string $space = null,
    ): void;
}
