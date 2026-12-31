<?php

declare(strict_types=1);

namespace Flex\Runtime\Operations;

/**
 * Transport channel through which an operation entered the OperationPipeline.
 */
enum OperationChannel: string
{
    case REST = 'rest';
    case WIRE = 'wire';
    case MCP = 'mcp';
    case IN_PROCESS = 'in_process';
}
