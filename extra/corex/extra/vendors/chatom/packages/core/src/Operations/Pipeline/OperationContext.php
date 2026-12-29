<?php

declare(strict_types=1);

namespace Chatom\Operations\Pipeline;

use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Operations\Exceptions\PipelineViolationException;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * What a stage sees of one running operation: fixed facts (operation, space, connection, actor) plus a
 * typed blackboard keyed by class name. Nothing here is bound in the container, so nested operations never
 * share a context. The target — space and connection — cannot change after the operation starts.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface OperationContext
{
    /** Operation id, e.g. "message.send". */
    public function operation(): string;

    /** Unique id of this run (correlation id in telemetry). */
    public function operationId(): string;

    public function space(): SpaceId;

    /** Database connection name of the space; every Db effect goes through it. */
    public function connection(): string;

    public function actor(): ActorRef;

    /** Kind of the acting actor; the operation's origin (human or agent). */
    public function origin(): ActorKind;

    /** Channel type the operation targets, when it targets a channel. */
    public function channelType(): ?string;

    public function phase(): Phase;

    /** The command as normalized so far. */
    public function command(): object;

    /**
     * Replace the command with a normalized copy of the same class. Allowed in Prepare and Validate only.
     *
     * @throws PipelineViolationException
     */
    public function replaceCommand(object $command): void;

    /**
     * Put a fact on the blackboard under its class name. A fact is written once; overwriting one is a
     * pipeline violation, so two stages can never race for the same key.
     *
     * @throws PipelineViolationException
     */
    public function put(object $fact): void;

    /**
     * @template T of object
     *
     * @param  class-string<T>  $fact
     * @return T
     *
     * @throws PipelineViolationException when the fact is absent
     */
    public function get(string $fact): object;

    /** @param  class-string  $fact */
    public function has(string $fact): bool;

    /**
     * Declare that the persisted transition changed nothing (idempotent no-op): Project, Record and
     * AfterCommit are skipped. Allowed in Persist only.
     *
     * @throws PipelineViolationException
     */
    public function markUnchanged(): void;

    public function changed(): bool;
}
