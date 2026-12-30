<?php

declare(strict_types=1);

namespace FlexCMS\Tools\Internal;

use Closure;
use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
use FlexCMS\Tools\Contracts\ToolExecutionGuard;
use FlexCMS\Tools\Data\ToolCall;
use FlexCMS\Tools\Data\ToolDescriptor;
use FlexCMS\Tools\Data\ToolOutcome;
use FlexCMS\Tools\Data\ToolResult;
use FlexCMS\Tools\Errors\Enums\ToolsErrorCode;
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
