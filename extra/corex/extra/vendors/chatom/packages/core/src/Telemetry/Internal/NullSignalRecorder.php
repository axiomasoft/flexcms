<?php

declare(strict_types=1);

namespace Chatom\Telemetry\Internal;

use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Enums\SignalName;
use Packman\Attributes\Internal;

/**
 * Core default: zero exporter, zero cardinality, zero I/O.
 */
#[Internal]
final class NullSignalRecorder implements SignalRecorder
{
    public function count(SignalName $signal, int $value, array $labels = []): void {}

    public function gauge(SignalName $signal, float $value, array $labels = []): void {}

    public function trace(string $name, array $fields = []): void {}
}
