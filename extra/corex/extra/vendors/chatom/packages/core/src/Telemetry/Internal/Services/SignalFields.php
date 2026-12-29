<?php

declare(strict_types=1);

namespace Chatom\Telemetry\Internal\Services;

use Chatom\Telemetry\Enums\SignalName;
use Chatom\Telemetry\Internal\Enums\MetricDeliveryError;
use Packman\Attributes\Internal;

/**
 * Stable operation and delivery records. Metric labels stay on the closed sets;
 * tenant, user and message ids are trace-only.
 */
#[Internal]
final class SignalFields
{
    /**
     * @param  array<string, mixed>  $protected
     * @return array{labels: array<string, string>, fields: array<string, mixed>}
     */
    public static function operation(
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
    ): array {
        $labels = LabelGuard::metric(SignalName::Operation, [
            'operation' => $operation,
            'plugin' => $plugin,
            'actor_kind' => $actorKind,
            'phase' => $phase,
            'outcome' => $outcome,
        ]);

        return [
            'labels' => $labels,
            'fields' => self::protectedFields([
                'id' => $id,
                'correlation' => $correlation,
                'space' => $space,
                'plugin' => $labels['plugin'] ?? 'other',
                'actor_kind' => $labels['actor_kind'] ?? 'other',
                'phase' => $labels['phase'] ?? 'other',
                'outcome' => $labels['outcome'] ?? 'rejected',
                'duration' => max(0, $duration),
                'retry' => max(0, $retry),
                'receipt' => $receipt,
            ], $protected),
        ];
    }

    /**
     * @param  array<string, mixed>  $protected
     * @return array{labels: array<string, string>, fields: array<string, mixed>}
     */
    public static function delivery(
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
    ): array {
        $bounded = MetricDeliveryError::fromCode($errorCode)->value;
        $labels = LabelGuard::metric(SignalName::DeliveryState, [
            'consumer' => $consumer,
            'status' => $status,
            'lease' => $lease,
            'error_code' => $bounded,
        ]);

        return [
            'labels' => $labels,
            'fields' => self::protectedFields([
                'event' => $event,
                'delivery' => $deliveryId,
                'consumer' => $labels['consumer'] ?? 'other',
                'destination_hash' => hash('sha256', $destinationKey),
                'attempt' => max(0, $attempt),
                'status' => $labels['status'] ?? 'other',
                'lease' => $labels['lease'] ?? 'none',
                'latency' => max(0, $latency),
                'error_code' => $labels['error_code'] ?? $bounded,
            ], $protected),
        ];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $protected
     * @return array<string, mixed>
     */
    private static function protectedFields(array $fields, array $protected): array
    {
        foreach ($protected as $key => $value) {
            if (! is_scalar($value) && $value !== null) {
                continue;
            }
            $name = strtolower($key);

            if (in_array($name, ['tenant', 'user', 'message'], true)) {
                if (is_string($value) && $value !== '') {
                    $fields[$key] = $value;
                }

                continue;
            }

            if (Redactor::deniedKey($name)) {
                $fields[$key] = $value;
            }
        }

        return Redactor::fields($fields);
    }
}
