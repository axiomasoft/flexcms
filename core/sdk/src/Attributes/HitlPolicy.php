<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Attributes;

/**
 * Human-in-the-loop policy of an operation (`ConfirmationGate`, `CF-19`).
 */
enum HitlPolicy: string
{
    case NONE = 'none';
    case OPTIONAL_ELICITATION = 'optional_elicitation';
    case REQUIRED_CONFIRMATION_GATE = 'required_confirmation_gate';

    #[\NoDiscard]
    public function requiresConfirmation(): bool
    {
        return $this === self::REQUIRED_CONFIRMATION_GATE;
    }
}
