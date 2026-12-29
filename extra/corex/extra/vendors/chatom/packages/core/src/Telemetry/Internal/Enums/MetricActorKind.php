<?php

declare(strict_types=1);

namespace Chatom\Telemetry\Internal\Enums;

use Packman\Attributes\Internal;

/** Closed actor-kind metric label. Raw actor ids never become labels. */
#[Internal]
enum MetricActorKind: string
{
    case Human = 'human';
    case Agent = 'agent';
    case Operator = 'operator';
    case System = 'system';
    case Other = 'other';

    public static function fromActor(string $raw): self
    {
        return match ($raw) {
            'human', 'user', 'member' => self::Human,
            'agent' => self::Agent,
            'operator' => self::Operator,
            'system' => self::System,
            'other' => self::Other,
            default => self::Other,
        };
    }
}
