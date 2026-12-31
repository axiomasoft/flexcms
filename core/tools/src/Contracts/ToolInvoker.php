<?php

declare(strict_types=1);

namespace Flex\Tools\Contracts;

use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Tools\Data\ToolCall;
use Flex\Tools\Data\ToolResult;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
interface ToolInvoker
{
    public function invoke(RequestContext $context, ToolCall $call): ToolResult;
}
