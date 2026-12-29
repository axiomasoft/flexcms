<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Facts;

use Chatom\Operations\Pipeline\OperationContext;
use Closure;
use Packman\Attributes\Internal;

#[Internal]
final class PendingProjections
{
    /** @var list<Closure(): object> */
    private array $factories = [];

    public static function of(OperationContext $context): self
    {
        if (! $context->has(self::class)) {
            $context->put(new self);
        }

        return $context->get(self::class);
    }

    /** @param Closure(): object $factory */
    public function add(Closure $factory): void
    {
        $this->factories[] = $factory;
    }

    public function publish(OperationContext $context): void
    {
        foreach ($this->factories as $factory) {
            $context->put($factory());
        }
    }
}
