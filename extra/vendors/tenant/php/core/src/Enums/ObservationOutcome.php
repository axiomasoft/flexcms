<?php

declare(strict_types=1);

namespace Tenant\Enums;

use Packman\Attributes\Api;

/** Coarse result of an observed transition, for metrics and alerting. */
#[Api(since: '1.0')]
enum ObservationOutcome: string
{
    case Success = 'success';
    case Failure = 'failure';
    case Poisoned = 'poisoned';
}
