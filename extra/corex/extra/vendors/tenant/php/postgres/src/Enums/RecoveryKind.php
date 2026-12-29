<?php

declare(strict_types=1);

namespace Tenant\Postgres\Enums;

use Packman\Attributes\Api;

/** What a RecoveryIntent restores into. */
#[Api(since: '1.0')]
enum RecoveryKind: string
{
    /** Back into the archived logical resource. */
    case Restore = 'restore';
    /** Into a different logical resource. */
    case Clone = 'clone';
}
