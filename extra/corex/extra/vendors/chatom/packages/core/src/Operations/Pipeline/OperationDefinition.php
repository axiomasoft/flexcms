<?php

declare(strict_types=1);

namespace Chatom\Operations\Pipeline;

use Chatom\Operations\Contracts\ReceiptPolicy;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * A plugin operation: an id "<plugin-segment>.<verb>", its command class and an optional idempotency policy. Its
 * stages are contributed with PluginRegistrar::stage(); core wraps them in the mandatory envelope (space transaction,
 * receipts, core.record-outbox, core.dispatch-events), which a plugin cannot remove or reorder.
 *
 *     OperationDefinition::make('forum.create-topic')
 *         ->receipts(ForumReceiptPolicy::class)
 *         ->command(CreateTopicCommand::class);
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class OperationDefinition
{
    /**
     * @param  class-string<ReceiptPolicy>|null  $receipts
     * @param  class-string|null  $command
     */
    public function __construct(
        public string $id,
        public ?string $receipts = null,
        public ?string $command = null,
    ) {}

    public static function make(string $id): self
    {
        return new self($id);
    }

    /** @param  class-string<ReceiptPolicy>  $policy */
    public function receipts(string $policy): self
    {
        return new self($this->id, $policy, $this->command);
    }

    /** @param  class-string  $command  OperationContext::command() is an instance of this class */
    public function command(string $command): self
    {
        return new self($this->id, $this->receipts, $command);
    }
}
