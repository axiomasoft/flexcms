<?php

declare(strict_types=1);

namespace Tenant\Enums;

use Packman\Attributes\Api;

/** The runtime transition a RuntimeObservation reports. */
#[Api(since: '1.0')]
enum ObservationKind: string
{
    /** A frame was activated and published. */
    case Entered = 'entered';
    /** Activation failed and was rolled back; the previous context stays published. */
    case ActivationFailed = 'activation_failed';
    /** The callback of run() threw; the frame is still restored. */
    case CallbackFailed = 'callback_failed';
    /** A frame was restored and the previous context published again. */
    case Restored = 'restored';
    /** Restoring a frame could not be proven; the runtime poisons itself next. */
    case RestoreFailed = 'restore_failed';
    /** The runtime is poisoned and refuses all further work. */
    case Poisoned = 'poisoned';

    public function outcome(): ObservationOutcome
    {
        return match ($this) {
            self::Entered, self::Restored => ObservationOutcome::Success,
            self::ActivationFailed, self::CallbackFailed, self::RestoreFailed => ObservationOutcome::Failure,
            self::Poisoned => ObservationOutcome::Poisoned,
        };
    }
}
