<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Observability\Enums;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
enum OperationOutcome: string
{
    case Succeeded = 'succeeded';
    case Cancelled = 'cancelled';
    case Skipped = 'skipped';
}
