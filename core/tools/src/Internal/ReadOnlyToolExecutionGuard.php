<?php

declare(strict_types=1);

namespace Flex\Tools\Internal;

use Closure;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Tools\Contracts\ToolExecutionGuard;
use Flex\Tools\Data\ToolCall;
use Flex\Tools\Data\ToolDescriptor;
use Flex\Tools\Data\ToolOutcome;
use Flex\Tools\Data\ToolResult;
use Flex\Tools\Errors\Enums\ToolsErrorCode;
use Override;
use Packman\Attributes\Internal;

/** Default guard: admits read tools only; mutations require a consumer guard. */
#[Internal]
final class ReadOnlyToolExecutionGuard implements ToolExecutionGuard
{
    #[Override]
    public function execute(ToolDescriptor $tool, RequestContext $context, ToolCall $call, Closure $effect): ToolResult
    {
        if ($tool->sideEffect !== 'read') {
            return new ToolResult(
                outcome: ToolOutcome::NotExecuted,
                structuredData: null,
                errorCode: ToolsErrorCode::ApprovalRequired->value,
                operationKey: $call->operationKey,
                replayed: false,
            );
        }

        return $effect();
    }
}
