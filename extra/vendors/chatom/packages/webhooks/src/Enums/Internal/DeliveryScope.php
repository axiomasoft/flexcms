<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Enums\Internal;

use Packman\Attributes\Internal;

/**
 * Who an endpoint may receive events for. Storage is the space's own connection.
 * Trusted-global requires a finite space allowlist on that destination revision.
 */
#[Internal]
enum DeliveryScope: string
{
    case Storage = 'storage';
    case Space = 'space';
    case TrustedGlobal = 'trusted_global';
}
