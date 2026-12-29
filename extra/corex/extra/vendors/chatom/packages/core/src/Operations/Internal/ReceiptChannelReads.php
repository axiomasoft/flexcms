<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Messages\Internal\Reads\TransactionEpochs;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Spaces\Data\SpaceId;
use Closure;
use LogicException;
use Packman\Attributes\Internal;

/** Owner-only current-read frame for receipt resources that did not exist when Lock ran. */
#[Internal]
final class ReceiptChannelReads
{
    /** @var list<OperationContext> */
    private array $contexts = [];

    public function __construct(private readonly TransactionEpochs $epochs) {}

    /** @template T
     * @param  Closure(): T  $work
     * @return T
     */
    public function run(OperationContext $context, Closure $work): mixed
    {
        $this->contexts[] = $context;

        try {
            return $work();
        } finally {
            array_pop($this->contexts);
        }
    }

    public function applies(SpaceId $space, ActorRef $actor): bool
    {
        $context = $this->contexts === [] ? null : $this->contexts[array_key_last($this->contexts)];

        if ($context === null || $context->space()->value !== $space->value || ! $context->actor()->equals($actor)) {
            return false;
        }

        try {
            $this->epochs->assertOperation($context, [Phase::Reauthorize]);

            return true;
        } catch (LogicException) {
            return false;
        }
    }
}
