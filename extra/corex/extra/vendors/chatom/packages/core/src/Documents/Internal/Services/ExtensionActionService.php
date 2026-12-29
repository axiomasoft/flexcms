<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Documents\Internal\Data\ExtensionActionReceipt;
use Chatom\Documents\Internal\Data\NodeActionInput;
use Chatom\Documents\Internal\Pipeline\NodeActionOutcome;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Operations\Exceptions\ReceiptIntentException;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Internal\Pipeline\OperationStarts;
use Chatom\Operations\Internal\Pipeline\ReceiptVerdict;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\Values;
use Chatom\Telemetry\Enums\MetricOperation;
use Chatom\Telemetry\Enums\MetricOutcome;
use Chatom\Telemetry\Signals;
use Packman\Attributes\Internal;

/** The node-action entry point; authorization, locking, receipts and facts run as stages. */
#[Internal]
final readonly class ExtensionActionService
{
    public function __construct(private OperationRunner $runner, private OperationStarts $starts, private SpaceRegistry $spaces, private ScopeResolver $scopes, private Signals $signals) {}

    /**
     * @param  scalar|array<array-key, mixed>|null  $value
     * @return array<string, mixed>
     */
    public function act(
        Message $message,
        string $instanceId,
        string $actionId,
        mixed $value,
        Actor $actor,
        ?string $idempotencyKey = null,
        ?string $space = null,
        bool $receiptOnly = false,
    ): array {
        return $this->actWithReceipt(
            message: $message,
            instanceId: $instanceId,
            actionId: $actionId,
            value: $value,
            actor: $actor,
            idempotencyKey: $idempotencyKey,
            space: $space,
            receiptOnly: $receiptOnly,
        )->viewerState;
    }

    /** @param scalar|array<array-key, mixed>|null $value */
    public function actWithReceipt(
        Message $message,
        string $instanceId,
        string $actionId,
        mixed $value,
        Actor $actor,
        ?string $idempotencyKey = null,
        ?string $space = null,
        bool $receiptOnly = false,
    ): ExtensionActionReceipt {
        if ($receiptOnly && ($idempotencyKey === null || $idempotencyKey === '')) {
            throw ReceiptIntentException::forMessage('Committed receipt replay requires a client key.');
        }

        $target = $this->spaces->get($this->spaceOf(message: $message, space: $space));
        $input = new NodeActionInput(messageId: Values::string($message->getKey()), channelId: Values::string($message->getAttribute('channel_id')), space: $target->getId(), instanceId: $instanceId, actionId: $actionId, value: $value, actor: $actor, idempotencyKey: $idempotencyKey === '' ? null : $idempotencyKey, receiptOnly: $receiptOnly);

        try {
            $run = $this->runner->run($this->starts->for(operation: 'node.act', space: $target, actor: $actor, command: $input));
        } catch (ActionNotAllowedException $exception) {
            $this->signals->sendOutcome(operation: MetricOperation::ExtensionAct->value, outcome: MetricOutcome::Rejected->value);

            throw $exception;
        } catch (ReceiptConflictException $exception) {
            $this->signals->sendOutcome(operation: MetricOperation::ExtensionAct->value, outcome: MetricOutcome::Conflict->value);

            throw $exception;
        }
        $outcome = $run->get(NodeActionOutcome::class);
        $verdict = $run->get(ReceiptVerdict::class);
        $receipt = $verdict->code;
        $this->signals->sendOutcome(operation: MetricOperation::ExtensionAct->value, outcome: MetricOutcome::fromReceipt($receipt->value)->value);

        return new ExtensionActionReceipt(version: $outcome->version, data: $outcome->data, viewerState: $outcome->state, receipt: $receipt, eventId: $verdict->deliveryIntentId);
    }

    /**
     * The concrete space name for the child-row lookup: the request selector, then
     * the message discriminator. Unknown names never fall back to default.
     */
    private function spaceOf(Message $message, ?string $space): string
    {
        if (is_string($space) && $space !== '') {
            return $this->scopes->requireSpace($space);
        }

        return $this->scopes->spaceIdFromModel($message);
    }
}
