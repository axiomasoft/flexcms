<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Contracts;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Packman\Attributes\Internal;

/**
 * An internal command that runs through an operation pipeline. The target space and the identity are fixed for the
 * whole run: a normalized copy that names another space, actor, channel, target or receipt key is a pipeline
 * violation (PIPELINE_IDENTITY_CHANGED).
 */
#[Internal]
interface OperationCommand
{
    /** Space id the command targets; null = the default space. */
    public function targetSpace(): ?string;

    /**
     * The trusted identity of the command: who acts (`actor`, compared with ActorRef::equals), on which channel and
     * target, under which receipt key. Payload fields a stage may normalize are not part of it.
     *
     * @return array<string, Actor|ActorRef|string|int|null>
     */
    public function identity(): array;
}
