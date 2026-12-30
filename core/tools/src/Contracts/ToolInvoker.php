<?php

declare(strict_types=1);

namespace FlexCMS\Tools\Contracts;

use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
use FlexCMS\Tools\Data\ToolCall;
use FlexCMS\Tools\Data\ToolResult;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
interface ToolInvoker
{
    public function invoke(RequestContext $context, ToolCall $call): ToolResult;
}
