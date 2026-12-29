<?php

declare(strict_types=1);

namespace Chatom\Telemetry\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Closed signal catalog (SIG-*). Metric labels are the allow list per case.
 *
 * @api
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum SignalName: string
{
    case SendOutcome = 'SIG-SEND-OUTCOME';
    case OutboxAge = 'SIG-OUTBOX-AGE';
    case DeliveryOutcome = 'SIG-DELIVERY-ATTEMPT';
    case Dlq = 'SIG-DLQ';
    case ProjDrift = 'SIG-PROJ-DRIFT';
    case RecoveryFail = 'SIG-RECOVERY-FAIL';
    case Corr = 'SIG-CORR';
    case AgentsLoopStopped = 'agents.loop_stopped';
    case AfterCommitFail = 'SIG-AFTER-COMMIT-FAIL';
    case Operation = 'SIG-OPERATION';
    case DeliveryState = 'SIG-DELIVERY';

    public function unit(): string
    {
        return match ($this) {
            self::OutboxAge => 'seconds',
            self::Corr => 'n/a',
            default => 'count',
        };
    }

    /**
     * @return list<string>
     */
    public function allowedLabels(): array
    {
        return match ($this) {
            self::SendOutcome => ['operation', 'outcome'],
            self::OutboxAge => ['outcome'],
            self::DeliveryOutcome => ['outcome', 'failure_class'],
            self::Dlq => ['failure_class'],
            self::ProjDrift => ['projection'],
            self::RecoveryFail => ['outcome'],
            self::Corr, self::AgentsLoopStopped => [],
            self::AfterCommitFail => ['operation'],
            self::Operation => ['operation', 'plugin', 'actor_kind', 'phase', 'outcome'],
            self::DeliveryState => ['consumer', 'status', 'lease', 'error_code'],
        };
    }

    public function isMetric(): bool
    {
        return $this !== self::Corr;
    }
}
