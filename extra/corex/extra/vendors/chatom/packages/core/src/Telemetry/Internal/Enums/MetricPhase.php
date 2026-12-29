<?php

declare(strict_types=1);

namespace Chatom\Telemetry\Internal\Enums;

use Packman\Attributes\Internal;

/** Pipeline phases plus the operator inspect/apply actions. */
#[Internal]
enum MetricPhase: string
{
    case Prepare = 'prepare';
    case Authorize = 'authorize';
    case Validate = 'validate';
    case Lock = 'lock';
    case Reauthorize = 'reauthorize';
    case Persist = 'persist';
    case Project = 'project';
    case Record = 'record';
    case AfterCommit = 'after_commit';
    case Inspect = 'inspect';
    case Apply = 'apply';
    case Other = 'other';

    public static function fromPhase(string $raw): self
    {
        return self::tryFrom($raw) ?? self::Other;
    }
}
