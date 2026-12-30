<?php

declare(strict_types=1);

namespace FlexCMS\Tools\Internal;

use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
use FlexCMS\Operations\Validation\Data\JsonObject;
use FlexCMS\Tools\Contracts\ToolPolicy;
use FlexCMS\Tools\Data\ToolDescriptor;
use Override;
use Packman\Attributes\Internal;

/** Default deny-all tool policy; consumer adapters may replace the binding. */
#[Internal]
final class DenyToolPolicy implements ToolPolicy
{
    #[Override]
    public function discover(ToolDescriptor $tool, RequestContext $context): bool
    {
        return false;
    }

    #[Override]
    public function invoke(ToolDescriptor $tool, RequestContext $context, JsonObject $arguments): bool
    {
        return false;
    }
}
