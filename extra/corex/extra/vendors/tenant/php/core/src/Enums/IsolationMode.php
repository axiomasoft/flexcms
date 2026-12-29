<?php

declare(strict_types=1);

namespace Tenant\Enums;

use Packman\Attributes\Api;

/** How a selection or active context isolates work; the value is the `mode` field of tenant.context/1. */
#[Api(since: '1.0')]
enum IsolationMode: string
{
    /** One logical tenant out of many, resolved by the host. */
    case Tenant = 'tenant';

    /** A host-enforced single installation; always uses the `single` profile, version 1. */
    case Single = 'single';

    /** An explicit control-plane selection; it carries no tenant identity. */
    case Central = 'central';
}
