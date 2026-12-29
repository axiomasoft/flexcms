<?php

declare(strict_types=1);

namespace Chatom\Spaces\Exceptions;

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Spaces\Data\TenantKey;
use Packman\Attributes\Api;

/**
 * A queued chatom job runs in another tenant than the one it was dispatched in, or with no tenant when it had one. The
 * job fails closed before it reads anything; restoring the tenant on the worker is the host tenancy library's job.
 */
#[Api(since: '1.0')]
final class TenantContextMismatchException extends InvalidConfigurationException
{
    public static function between(?TenantKey $dispatched, ?TenantKey $current): self
    {
        return new self(
            ErrorCode::StaleScope->value,
            ErrorCode::StaleScope->category(),
            'The chatom job was dispatched in another tenant context than the worker runs in.',
            ['dispatched' => $dispatched?->value, 'current' => $current?->value],
        );
    }
}
