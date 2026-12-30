<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Messaging\Internal;

use Closure;
use FlexCMS\Foundation\Messaging\Contracts\TraceContextBridge;
use FlexCMS\Foundation\Observability\Data\OperationContext;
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
