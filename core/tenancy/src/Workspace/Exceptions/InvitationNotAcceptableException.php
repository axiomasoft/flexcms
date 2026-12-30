<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Workspace\Exceptions;

use FlexCMS\Tenancy\Errors\Enums\TenancyErrorCode;
use Packman\Attributes\Api;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;
use Packman\Errors\Exceptions\CodedException;

/**
 * Thrown by {@see FlexCMS\Tenancy\Workspace\Internal\Models\Invitation::accept()} for a
 * revoked, already-accepted, or (persisted-or-lazily) expired invitation —
 * the domain-level counterpart of the HTTP 410 returned by the HTTP endpoint (mapping
 * to an actual response is the route layer's concern, out of this item's
 * scope).
 */
#[Api(since: '1.0')]
final class InvitationNotAcceptableException extends CodedException
{
    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(code: TenancyErrorCode::InvitationNotAcceptableException, category: ErrorCategory::Conflict, retryable: false);
    }
}
