<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Stages;

use Chatom\Operations\Internal\Pipeline\Facts\PendingEvents;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Illuminate\Contracts\Events\Dispatcher;
use Packman\Attributes\Internal;

/**
 * core.dispatch-events (AfterCommit): announces the operation's domain events to application listeners.
 * Runs after commit, so a failing listener is reported and never rolls the operation back.
 */
#[Internal]
final readonly class DispatchDomainEvents implements Stage
{
    public function __construct(private Dispatcher $events) {}

    public function handle(OperationContext $context): void
    {
        if (! $context->has(PendingEvents::class)) {
            return;
        }

        foreach ($context->get(PendingEvents::class)->all() as $factory) {
            $this->events->dispatch($factory());
        }
    }
}
