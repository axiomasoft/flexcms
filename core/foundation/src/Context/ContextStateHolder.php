<?php

declare(strict_types=1);

namespace Flex\Foundation\Context;

use Closure;
use Flex\Kernel\Runtime\Resettable;
use LogicException;

final class ContextStateHolder implements Resettable
{
    private ExecutionContext|UnboundContext $current;

    private ?object $principal = null;

    /** @var list<Closure(): void> */
    private array $flushCallbacks = [];

    public function __construct()
    {
        $this->current = UnboundContext::instance();
    }

    public function current(): ExecutionContext|UnboundContext
    {
        return $this->current;
    }

    public function isBound(): bool
    {
        return $this->current instanceof ExecutionContext;
    }

    public function require(): ExecutionContext
    {
        if (! $this->current instanceof ExecutionContext) {
            throw new LogicException('No active ExecutionContext is bound.');
        }

        return $this->current;
    }

    public function bind(ExecutionContext $ctx): ExecutionContext|UnboundContext
    {
        $previous = $this->current;
        $this->current = $ctx;

        return $previous;
    }

    public function restore(ExecutionContext|UnboundContext $previous): void
    {
        $this->current = $previous;
    }

    public function setPrincipal(?object $principal): void
    {
        $this->principal = $principal;
    }

    public function principal(): ?object
    {
        return $this->principal;
    }

    /** @param Closure(): void $callback */
    public function registerFlushCallback(Closure $callback): void
    {
        $this->flushCallbacks[] = $callback;
    }

    public function reset(): void
    {
        $this->current = UnboundContext::instance();
        $this->principal = null;
        foreach ($this->flushCallbacks as $callback) {
            $callback();
        }
    }
}
