<?php

declare(strict_types=1);

namespace Chatom\Telemetry\Internal\Services;

use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Enums\SignalName;
use Packman\Attributes\Internal;

/**
 * In-process adapter for tests. One allowed adapter beside the no-op default.
 */
#[Internal]
final class RecordingSignalRecorder implements SignalRecorder
{
    /**
     * @var list<array{type: string, signal?: string, value?: int|float, labels: array<string, string>, name?: string, fields?: array<string, mixed>}>
     */
    private array $events = [];

    public function count(SignalName $signal, int $value, array $labels = []): void
    {
        if (! $signal->isMetric()) {
            return;
        }

        $this->events[] = [
            'type' => 'count',
            'signal' => $signal->value,
            'value' => $value,
            'labels' => LabelGuard::metric(signal: $signal, labels: $labels),
        ];
    }

    public function gauge(SignalName $signal, float $value, array $labels = []): void
    {
        if (! $signal->isMetric()) {
            return;
        }

        $this->events[] = [
            'type' => 'gauge',
            'signal' => $signal->value,
            'value' => $value,
            'labels' => LabelGuard::metric(signal: $signal, labels: $labels),
        ];
    }

    public function trace(string $name, array $fields = []): void
    {
        $this->events[] = [
            'type' => 'trace',
            'name' => $name,
            'labels' => [],
            'fields' => Redactor::fields($fields),
        ];
    }

    /**
     * @return list<array{type: string, signal?: string, value?: int|float, labels: array<string, string>, name?: string, fields?: array<string, mixed>}>
     */
    public function events(): array
    {
        return $this->events;
    }
}
