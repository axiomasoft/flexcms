<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Intent;

/**
 * Closed finite-state machine for 3-phase remote custody intents.
 * Expired `submitting` intents MUST transition strictly to `uncertain` (never back to `pending`).
 */
enum IntentState: string
{
    case Pending = 'pending';
    case Submitting = 'submitting';
    case Completed = 'completed';
    case Published = 'published';
    case Uncertain = 'uncertain';
    case Superseded = 'superseded';
    case ExpiredStale = 'expired_stale';
    case DeadLetter = 'dead_letter';
    case Failed = 'failed';

    public function canTransitionTo(self $target): bool
    {
        return match ($this) {
            self::Pending => in_array($target, [
                self::Submitting,
                self::Superseded,
                self::ExpiredStale,
                self::DeadLetter,
            ], true),
            self::Submitting => in_array($target, [
                self::Completed,
                self::Published,
                self::Uncertain,
                self::Superseded,
                self::ExpiredStale,
                self::DeadLetter,
                self::Failed,
            ], true),
            self::Uncertain => in_array($target, [
                self::Completed,
                self::Published,
                self::Uncertain,
                self::Superseded,
                self::ExpiredStale,
                self::DeadLetter,
                self::Failed,
            ], true),
            self::Completed,
            self::Published,
            self::Superseded,
            self::ExpiredStale,
            self::DeadLetter,
            self::Failed => false,
        };
    }

    public function assertTransitionAllowed(self $target): void
    {
        if (! $this->canTransitionTo($target)) {
            throw new InvalidIntentTransitionException(sprintf(
                'Forbidden intent state transition "%s" -> "%s".',
                $this->value,
                $target->value,
            ));
        }
    }

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Completed,
            self::Published,
            self::Superseded,
            self::ExpiredStale,
            self::DeadLetter,
            self::Failed => true,
            default => false,
        };
    }
}
