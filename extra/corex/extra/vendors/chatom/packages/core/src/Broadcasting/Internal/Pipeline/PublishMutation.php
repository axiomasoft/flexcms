<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Pipeline;

use Chatom\Broadcasting\Internal\Services\BroadcastWakeup;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

/** A failed wake never loses the durable obligation captured in Record. */
#[Internal]
final readonly class PublishMutation implements Stage
{
    public function __construct(private BroadcastWakeup $wakeup) {}

    public function handle(OperationContext $context): void
    {
        $this->wakeup->wake($context->space());
    }
}
