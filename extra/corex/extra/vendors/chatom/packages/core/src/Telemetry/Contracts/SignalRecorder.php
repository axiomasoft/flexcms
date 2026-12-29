<?php

declare(strict_types=1);

namespace Chatom\Telemetry\Contracts;

use Chatom\Telemetry\Enums\SignalName;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Transport-neutral optional telemetry (E-SIGNAL). The default is no-op.
 * Metric labels must be closed enums. Correlation belongs in traces, not labels.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface SignalRecorder
{
    /**
     * @param  array<string, string>  $labels
     */
    public function count(SignalName $signal, int $value, array $labels = []): void;

    /**
     * @param  array<string, string>  $labels
     */
    public function gauge(SignalName $signal, float $value, array $labels = []): void;

    /**
     * Protected log/trace fields. Bodies, secrets, tokens, and viewer projections
     * are redacted. Correlation ids are allowed and carry no authority.
     * Signals redacts operation and delivery fields before handing them to the recorder.
     *
     * @param  array<string, mixed>  $fields
     */
    public function trace(string $name, array $fields = []): void;
}
