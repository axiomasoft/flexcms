<?php

declare(strict_types=1);

namespace Chatom\Forum\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Forum\Enums\ForumErrorCode;
use Packman\Attributes\Api;
use Packman\Errors\Data\ErrorDescriptor;

/**
 * Thrown fail-fast (config honesty) when config('chatom-forum.space') names a space the
 * forum cannot run on. The forum runs on its OWN chatom space so its
 * channels/messages/members are isolated from the default messenger; pointing it at
 * the shared 'default' space is a distinct, unsupported scenario in v1 (the per-space
 * table-map naming and the need to not clobber the core default space preclude it).
 * A clear exception at registration beats a silent UnknownSpaceException at first use.
 */
#[Api(since: '1.0')]
final class ForumSpaceMisconfiguredException extends ChatomException
{
    public static function sharedCompanionTable(string $spaceId, string $otherId, string $table): self
    {
        return new self(
            ForumErrorCode::SpaceMisconfigured->value,
            ForumErrorCode::SpaceMisconfigured->category(),
            "FORUM_MULTIPLE_CONTEXTS: Space [{$spaceId}] would share forum companion table [{$table}] on the same connection as [{$otherId}]. "
            .'Dedicated spaces fail closed; an alias of one storage namespace or a distinct connection is required.',
        );
    }

    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: ForumErrorCode::SpaceMisconfigured,
            category: ForumErrorCode::SpaceMisconfigured->problemCategory(),
            retryable: false,
            details: $this->context(),
        );
    }
}
