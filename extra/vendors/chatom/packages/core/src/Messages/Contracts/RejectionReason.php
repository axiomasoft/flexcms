<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Packman\Attributes\Api;

/**
 * Why a message was rejected. Core reasons are the cases of RejectionCode; a plugin declares its own string-backed
 * enum whose codes start with its plugin id ("acme.badge.empty"). The code is the machine `reason` string of the
 * message_rejected problem, so it never changes once published. Hosts read it from MessageRejectedException::reason(),
 * so it is part of the Api surface even though plugins implement it.
 */
#[Api(since: '1.0')]
interface RejectionReason
{
    public function code(): string;
}
