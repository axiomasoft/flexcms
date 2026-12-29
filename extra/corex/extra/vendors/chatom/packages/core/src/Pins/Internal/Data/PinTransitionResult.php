<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Data;

use Chatom\Pins\Internal\Enums\PinTransitionCode;
use Chatom\Pins\Models\Pin;
use Packman\Attributes\Internal;

/**
 * Typed outcome of one pin command after locks are held.
 */
#[Internal]
final readonly class PinTransitionResult
{
    public function __construct(
        public PinTransitionCode $code,
        public ?Pin $pin = null,
    ) {}

    public static function unchanged(?Pin $pin = null): self
    {
        return new self(code: PinTransitionCode::Unchanged, pin: $pin);
    }

    public static function created(Pin $pin): self
    {
        return new self(code: PinTransitionCode::Created, pin: $pin);
    }

    public static function rejected(PinTransitionCode $code): self
    {
        return new self(code: $code);
    }
}
