<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Data;

use Chatom\Reactions\Internal\Enums\ReactionTransitionCode;
use Chatom\Reactions\Models\Reaction;
use Packman\Attributes\Internal;

/**
 * Typed outcome of one reaction command after locks are held.
 */
#[Internal]
final readonly class ReactionTransitionResult
{
    public function __construct(
        public ReactionTransitionCode $code,
        public ?Reaction $reaction = null,
    ) {}

    public static function unchanged(?Reaction $reaction = null): self
    {
        return new self(code: ReactionTransitionCode::Unchanged, reaction: $reaction);
    }

    public static function created(Reaction $reaction): self
    {
        return new self(code: ReactionTransitionCode::Created, reaction: $reaction);
    }

    public static function rejected(ReactionTransitionCode $code): self
    {
        return new self(code: $code);
    }
}
