<?php

declare(strict_types=1);

namespace Flex\Wire\Server;

use RuntimeException;

final class PolicyEpochDriftException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The Wire authorization fence changed.');
    }
}
