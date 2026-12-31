<?php

declare(strict_types=1);

namespace Flex\Foundation\Messaging\Internal;

use Closure;
use Flex\Foundation\Messaging\Contracts\TraceContextBridge;
use Flex\Foundation\Observability\Data\OperationContext;
use Packman\Attributes\Internal;

#[Internal]
final class NullTraceContextBridge implements TraceContextBridge
{
    public function inject(array $metadata): array
    {
        return $metadata;
    }

    public function linkedConsumer(
        array $metadata,
        OperationContext $operation,
        Closure $work,
    ): mixed {
        return $work();
    }
}
