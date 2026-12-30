<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Server;

use FlexCMS\Wire\WireResult;
use RuntimeException;

/** @internal Forces rollback if the INSERT discovers a writer outside the lock protocol. */
final class WireReplayRace extends RuntimeException
{
    public function __construct(public readonly WireResult $replay)
    {
        parent::__construct('A Wire command was recorded before the current transaction could remember it.');
    }
}
