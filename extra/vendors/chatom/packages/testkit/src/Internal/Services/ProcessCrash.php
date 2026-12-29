<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Packman\Attributes\Internal;

/**
 * Crash is an observed OS process boundary (SIGKILL), not a catchable fake exception.
 */
#[Internal]
final class ProcessCrash
{
    public static function kill(ProcessWorker $worker): ActorOutcome
    {
        $backendPid = $worker->backendPid();
        $osPid = $worker->osPid();
        $worker->kill();

        return new ActorOutcome(
            actor: $worker->actor,
            status: 'crashed',
            backendPid: $backendPid,
            osPid: $osPid,
            sqlstate: null,
            message: 'SIGKILL at observed worker boundary',
        );
    }
}
