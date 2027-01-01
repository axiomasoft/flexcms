<?php

declare(strict_types=1);

namespace Flex\Foundation\Recovery\Contracts;

use Flex\Foundation\Recovery\Data\RecordedRestriction;
use Illuminate\Database\ConnectionInterface;

/** A package replays its own verified intents in the journal cursor's transaction. */
interface RestrictionOwner
{
    public function owner(): string;

    /** Return the number of records changed. Replaying a closed grant is idempotent. */
    public function replay(ConnectionInterface $connection, RecordedRestriction $record): int;
}
