<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Operations\Contracts\ReceiptPolicy as PublicReceiptPolicy;
use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptStrategy;
use Chatom\Operations\Internal\Pipeline\Stages\DispatchDomainEvents;
use Chatom\Operations\Internal\Pipeline\Stages\RecordOutboxIntents;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Packman\Attributes\Internal;

/**
 * An operation and its mandatory core stages (a core operation, or the envelope of a plugin operation). Within one phase the listed order is the fixed core chain;
 * contributed stages are placed around it but can never remove or reorder it. Terminal core stages are the closing
 * run of their phase: no contributed stage runs between or after them.
 */
#[Internal]
final readonly class OperationChain
{
    /**
     * @param  list<StageDefinition>  $stages  core stages ("core.*"), in chain order per phase
     * @param  class-string<ReceiptStrategy|PublicReceiptPolicy>|null  $receipts  idempotency policy when the command may carry a client key
     * @param  list<string>  $terminal  core stages that close their phase: every contributed stage of that phase runs
     *                                  before them (e.g. the core.validate-final-* checks of the final payload, and
     *                                  core.rate-limit, which charges the sender only for a send that passed them)
     * @param  string|null  $owner  plugin id of a plugin operation: its Persist stage comes from that plugin
     */
    public function __construct(
        public string $id,
        public array $stages,
        public ?string $receipts = null,
        public array $terminal = [],
        public ?string $owner = null,
    ) {}

    /** @param class-string<ReceiptStrategy|PublicReceiptPolicy>|null $receipts
     * The mandatory core envelope of a plugin operation: outbox record and event dispatch. */
    public static function forPlugin(string $id, string $owner, ?string $receipts): self
    {
        return new self(
            id: $id,
            stages: [
                StageDefinition::make('core.record-outbox')->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordOutboxIntents::class),
                StageDefinition::make('core.dispatch-events')->in(Phase::AfterCommit)->effects(Effects::Dispatch)->handledBy(DispatchDomainEvents::class),
            ],
            receipts: $receipts,
            terminal: ['core.record-outbox'],
            owner: $owner,
        );
    }
}
