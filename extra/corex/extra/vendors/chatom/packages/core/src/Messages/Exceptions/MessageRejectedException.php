<?php

declare(strict_types=1);

namespace Chatom\Messages\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Messages\Contracts\RejectionReason;
use Packman\Attributes\Api;

/**
 * Raised by a validation stage to abort the send pipeline. The reason's code is the machine-readable `reason`
 * surfaced to the caller (mapped to 422).
 */
#[Api(since: '1.0')]
final class MessageRejectedException extends ChatomException
{
    public function __construct(
        private readonly RejectionReason $reason,
        string $message = '',
    ) {
        parent::__construct(
            ErrorCode::MessageRejected->value,
            ErrorCode::MessageRejected->category(), $message !== '' ? $message : $reason->code(),
            [],
        );
    }

    public function reason(): RejectionReason
    {
        return $this->reason;
    }
}
