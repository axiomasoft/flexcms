<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Messaging\Internal;

use Closure;
use FlexCMS\Foundation\Messaging\Contracts\TraceContextBridge;
use FlexCMS\Foundation\Observability\Contracts\TracePropagation as OpenTelemetryBridge;
use FlexCMS\Foundation\Observability\Data\OperationContext;
use Packman\Attributes\Internal;

/**
 * Messaging binding for the Foundation OpenTelemetry adapter.
 * SDK names stay in {@see OpenTelemetryBridge}.
 */
#[Internal]
final readonly class OpenTelemetryTraceContextBridge implements TraceContextBridge
{
    public function __construct(
        private OpenTelemetryBridge $bridge,
    ) {}

    public function inject(array $metadata): array
    {
        return $this->bridge->inject(metadata: $metadata);
    }

    public function linkedConsumer(array $metadata, OperationContext $operation, Closure $work): mixed
    {
        return $this->bridge->linkedConsumer(metadata: $metadata, operation: $operation, work: $work);
    }
}
