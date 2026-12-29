<?php

declare(strict_types=1);

namespace Chatom\Telemetry;

use Chatom\Repair\Contracts\Projection;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Enums\SignalName;
use Chatom\Telemetry\Internal\NullSignalRecorder;
use Chatom\Telemetry\Internal\Services\SignalFields;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Thin helper around the optional recorder. Callers never pass deny labels.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class Signals
{
    public function __construct(
        private SignalRecorder $recorder,
    ) {}

    public function sendOutcome(string $operation, string $outcome): void
    {
        if ($this->recorder instanceof NullSignalRecorder) {
            return;
        }

        $this->recorder->count(
            SignalName::SendOutcome,
            1,
            [
                'operation' => $operation,
                'outcome' => $outcome,
            ],
        );
    }

    public function afterCommitFailure(string $operation, string $stage): void
    {
        if ($this->recorder instanceof NullSignalRecorder) {
            return;
        }

        $this->recorder->count(SignalName::AfterCommitFail, 1, ['operation' => $operation]);
        $this->recorder->trace(SignalName::AfterCommitFail->value, ['operation' => $operation, 'stage' => $stage]);
    }

    public function delivery(string $status, ?string $failureClass = null): void
    {
        if ($this->recorder instanceof NullSignalRecorder) {
            return;
        }

        $labels = ['outcome' => $status];

        if (is_string($failureClass) && $failureClass !== '') {
            $labels['failure_class'] = $failureClass;
        }

        $this->recorder->count(SignalName::DeliveryOutcome, 1, $labels);

        if ($status === 'dead') {
            $this->recorder->count(SignalName::Dlq, 1, $labels);
        }
    }

    public function recoveryFail(string $outcome): void
    {
        if ($this->recorder instanceof NullSignalRecorder) {
            return;
        }

        $this->recorder->count(
            SignalName::RecoveryFail,
            1,
            ['outcome' => $outcome],
        );
    }

    public function corr(string $operationId, string $operation): void
    {
        if ($this->recorder instanceof NullSignalRecorder) {
            return;
        }

        $this->recorder->trace('SIG-CORR', [
            'correlation_id' => $operationId,
            'operation' => $operation,
        ]);
    }

    public function outboxAge(float $seconds, int $due): void
    {
        if ($this->recorder instanceof NullSignalRecorder) {
            return;
        }

        $this->recorder->gauge(
            SignalName::OutboxAge,
            $seconds,
            ['outcome' => 'ok'],
        );
        $this->recorder->count(
            SignalName::OutboxAge,
            $due,
            ['outcome' => 'ok'],
        );
    }

    public function drift(Projection $projection): void
    {
        if ($this->recorder instanceof NullSignalRecorder) {
            return;
        }

        $this->recorder->count(
            SignalName::ProjDrift,
            1,
            ['projection' => $projection->value],
        );
    }

    /**
     * One operation observation. Labels are the closed set; tenant, user and message ids stay in the trace.
     *
     * @param  array<string, mixed>  $protected
     */
    public function operation(
        string $id,
        string $correlation,
        string $space,
        string $operation,
        string $plugin,
        string $actorKind,
        string $phase,
        string $outcome,
        int $duration,
        int $retry,
        string $receipt,
        array $protected = [],
    ): void {
        if ($this->recorder instanceof NullSignalRecorder) {
            return;
        }

        $record = SignalFields::operation(
            id: $id,
            correlation: $correlation,
            space: $space,
            operation: $operation,
            plugin: $plugin,
            actorKind: $actorKind,
            phase: $phase,
            outcome: $outcome,
            duration: $duration,
            retry: $retry,
            receipt: $receipt,
            protected: $protected,
        );
        $this->recorder->count(SignalName::Operation, 1, $record['labels']);
        $this->recorder->trace(SignalName::Operation->value, $record['fields']);
    }

    /**
     * One delivery-state observation. The destination is stored only as a hash.
     *
     * @param  array<string, mixed>  $protected
     */
    public function deliveryState(
        ?string $event,
        string $deliveryId,
        string $consumer,
        string $destinationKey,
        int $attempt,
        string $status,
        string $lease,
        int $latency,
        ?string $errorCode,
        array $protected = [],
    ): void {
        if ($this->recorder instanceof NullSignalRecorder) {
            return;
        }

        $record = SignalFields::delivery(
            event: $event,
            deliveryId: $deliveryId,
            consumer: $consumer,
            destinationKey: $destinationKey,
            attempt: $attempt,
            status: $status,
            lease: $lease,
            latency: $latency,
            errorCode: $errorCode,
            protected: $protected,
        );
        $this->recorder->count(SignalName::DeliveryState, 1, $record['labels']);
        $this->recorder->trace(SignalName::DeliveryState->value, $record['fields']);
    }
}
