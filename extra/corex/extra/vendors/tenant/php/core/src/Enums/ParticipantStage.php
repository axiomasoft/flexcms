<?php

declare(strict_types=1);

namespace Tenant\Enums;

use Packman\Attributes\Api;

/** When a participant activates; every resource participant runs before binding verification and every product participant after it. */
#[Api(since: '1.0')]
enum ParticipantStage: string
{
    /** Infrastructure such as the database, cache, session and storage facilities. */
    case Resource = 'resource';

    /** Product state that may rely on a verified binding. */
    case Product = 'product';
}
