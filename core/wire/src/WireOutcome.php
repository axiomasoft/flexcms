<?php

declare(strict_types=1);

namespace FlexCMS\Wire;

enum WireOutcome: string
{
    case Applied = 'applied';
    case NotApplied = 'not_applied';
    case Unknown = 'unknown';
}
