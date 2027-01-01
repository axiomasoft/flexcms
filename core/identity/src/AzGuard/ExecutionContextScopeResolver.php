<?php

declare(strict_types=1);

namespace Flex\Identity\AzGuard;

use AzGuard\Contracts\Scopes\AssignmentScopeResolver;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use Flex\Access\Data\RecordContext;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Http\Request;

final readonly class ExecutionContextScopeResolver implements AssignmentScopeResolver
{
    public function __construct(
        private ContextStateHolder $context,
    ) {}

    public function resolve(Request $request): ?AssignmentScopeRef
    {
        $current = $this->context->current();
        if (! $current instanceof ExecutionContext) {
            $fromRequest = $request->attributes->get(ExecutionContext::class);
            $current = $fromRequest instanceof ExecutionContext ? $fromRequest : null;
        }

        if (! $current instanceof ExecutionContext) {
            return null;
        }

        return RecordContext::fromDimension($current->scope)->assignment;
    }
}
