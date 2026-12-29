<?php

declare(strict_types=1);

namespace Tenant\Enums;

use Packman\Attributes\Api;

/** What the runtime currently publishes. */
#[Api(since: '1.0')]
enum ContextKind: string
{
    /** Nothing selected; tenant operations are refused and it never implies central access. */
    case Missing = 'missing';

    /** An explicit central selection for named control-plane facilities. */
    case Central = 'central';

    /** A resolved tenant or single-installation context. */
    case Active = 'active';
}
