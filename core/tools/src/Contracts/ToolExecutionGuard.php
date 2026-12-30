<?php

declare(strict_types=1);

namespace FlexCMS\Tools\Contracts;

use Closure;
use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
use FlexCMS\Tools\Data\ToolCall;
use FlexCMS\Tools\Data\ToolDescriptor;
use FlexCMS\Tools\Data\ToolResult;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ToolExecutionGuard
{
    /**
     * A local domain-key guard must run the effect and receipt in one transaction.
     * A non-committed callback result (including a caught handler/output error)
     * must roll back that transaction before returning NotExecuted. Returning
     * the result normally from a transaction closure commits pending writes.
     * Exceptions must also roll back. Provider-key effects cannot be rolled back
     * locally: preserve Committed or Unknown and reconcile using the same key.
     *
     * Exposed operations own their replay receipts. For a committed result,
     * return the result of this invocation's effect callback unchanged.
     *
     * @param  Closure():ToolResult  $effect
     */
    public function execute(ToolDescriptor $tool, RequestContext $context, ToolCall $call, Closure $effect): ToolResult;
}
