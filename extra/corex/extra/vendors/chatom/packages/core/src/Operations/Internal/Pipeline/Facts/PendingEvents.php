<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Facts;

use Chatom\Operations\Pipeline\OperationContext;
use Closure;
use Packman\Attributes\Internal;

/**
 * Domain events (#[Api] event classes) an operation announces after commit. Stages add factories, not
 * events: core.dispatch-events builds each event after the commit, so its view reflects committed rows
 * (e.g. derived rows persisted in Project). Mutable collector (one per run).
 */
#[Internal]
final class PendingEvents
{
    /** @var list<Closure(): object> */
    private array $factories = [];

    /** The run's collector, created on first use. */
    public static function of(OperationContext $context): self
    {
        if (! $context->has(self::class)) {
            $context->put(new self);
        }

        return $context->get(self::class);
    }

    /** @param  Closure(): object  $factory */
    public function add(Closure $factory): void
    {
        $this->factories[] = $factory;
    }

    /** @return list<Closure(): object> */
    public function all(): array
    {
        return $this->factories;
    }
}
