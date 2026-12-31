<?php

declare(strict_types=1);

namespace Flex\Foundation\Context;

use Closure;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Kernel\Runtime\Resettable;
use LogicException;

final class ContextStateHolder implements Resettable
{
    private ExecutionContext|UnboundContext $current;

    private ?Principal $principal = null;

    /** @var list<Closure(): void> */
    private array $flushCallbacks = [];

    /**
     * @param  (Closure(ExecutionContext|UnboundContext): void)|null  $publish  called on every change
     */
    public function __construct(private readonly ?Closure $publish = null)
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
        $this->enter($ctx);

        return $previous;
    }

    public function restore(ExecutionContext|UnboundContext $previous): void
    {
        $this->enter($previous);
    }

    private function enter(ExecutionContext|UnboundContext $context): void
    {
        $this->current = $context;
        if ($this->publish instanceof Closure) {
            ($this->publish)($context);
        }
    }

    public function setPrincipal(?Principal $principal): void
    {
        $this->principal = $principal;
    }

    public function principal(): ?Principal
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
        $this->enter(UnboundContext::instance());
        $this->principal = null;
        foreach ($this->flushCallbacks as $callback) {
            $callback();
        }
    }
}
