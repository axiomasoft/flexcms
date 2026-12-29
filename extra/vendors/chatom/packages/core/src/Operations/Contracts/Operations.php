<?php

declare(strict_types=1);

namespace Chatom\Operations\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Operations\Data\OperationResult;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Throwable;

/**
 * Runs a plugin operation through its compiled pipeline (the same runner as message.send).
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface Operations
{
    /**
     * @param  string  $operation  a plugin operation id, e.g. 'forum.create-topic'
     * @param  object  $command  an instance of the operation's command class
     *
     * @throws Throwable whatever a stage throws; nothing is written when a stage before AfterCommit fails
     */
    public function run(string $operation, SpaceId $space, ActorRef $actor, object $command): OperationResult;
}
