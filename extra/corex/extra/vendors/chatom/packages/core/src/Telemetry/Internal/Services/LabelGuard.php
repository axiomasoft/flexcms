<?php

declare(strict_types=1);

namespace Chatom\Telemetry\Internal\Services;

use BackedEnum;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Internal\Services\ProjectionRepairRegistry;
use Chatom\Telemetry\Enums\MetricOperation;
use Chatom\Telemetry\Enums\MetricOutcome;
use Chatom\Telemetry\Enums\SignalName;
use Chatom\Telemetry\Internal\Enums\MetricActorKind;
use Chatom\Telemetry\Internal\Enums\MetricDeliveryError;
use Chatom\Telemetry\Internal\Enums\MetricDeliveryStatus;
use Chatom\Telemetry\Internal\Enums\MetricLease;
use Chatom\Telemetry\Internal\Enums\MetricPhase;
use Packman\Attributes\Internal;
use Throwable;

/**
 * Drops deny labels and coerces remaining values onto closed enums.
 */
#[Internal]
final class LabelGuard
{
    /**
     * @param  array<string, mixed>  $labels
     * @return array<string, string>
     */
    public static function metric(SignalName $signal, array $labels): array
    {
        if (! $signal->isMetric()) {
            return [];
        }

        $allowed = $signal->allowedLabels();
        $clean = [];

        foreach ($labels as $key => $value) {
            if (! in_array($key, $allowed, true)) {
                continue;
            }

            $normalized = self::normalize(signal: $signal, key: $key, value: $value);

            if ($normalized !== null) {
                $clean[$key] = $normalized;
            }
        }

        return $clean;
    }

    private static function normalize(SignalName $signal, string $key, mixed $value): ?string
    {
        if (! is_string($value) && ! $value instanceof BackedEnum) {
            return null;
        }

        $raw = $value instanceof BackedEnum ? (string) $value->value : $value;

        return match ($key) {
            'operation' => MetricOperation::fromOperation($raw)->value,
            'outcome' => self::outcome(signal: $signal, raw: $raw),
            'failure_class' => in_array($raw, resolve(PluginContributions::class)->telemetryLabels('failure_class'), true) ? $raw : null,
            // Only projections with a registered rebuilder: core's and those of the enabled plugins.
            'projection' => resolve(ProjectionRepairRegistry::class)->find($raw) instanceof ProjectionRebuilder ? $raw : null,
            'plugin' => self::plugin($raw),
            'actor_kind' => MetricActorKind::fromActor($raw)->value,
            'phase' => MetricPhase::fromPhase($raw)->value,
            'consumer' => self::consumer($raw),
            'status' => MetricDeliveryStatus::fromStatus($raw)->value,
            'lease' => MetricLease::fromLease($raw)->value,
            'error_code' => MetricDeliveryError::fromCode($raw)->value,
            default => null,
        };
    }

    public static function plugin(string $raw): string
    {
        if ($raw === 'core' || $raw === 'other') {
            return $raw;
        }

        if (preg_match('/^[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)*$/D', $raw) !== 1) {
            return 'other';
        }

        return in_array($raw, self::catalogue('plugin'), true) ? $raw : 'other';
    }

    public static function consumer(string $raw): string
    {
        if ($raw === 'other') {
            return $raw;
        }

        if (preg_match('/^[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)+$/D', $raw) !== 1) {
            return 'other';
        }

        $reserved = ['core.broadcast', 'core.agent', 'core.audit', 'core.search', 'core.push', 'core.push.fanout'];

        return in_array($raw, [...$reserved, ...self::catalogue('consumer')], true) ? $raw : 'other';
    }

    /** @return list<string> */
    private static function catalogue(string $kind): array
    {
        if (! function_exists('app')) {
            return [];
        }

        try {
            if (! app()->bound(PluginContributions::class)) {
                return [];
            }
            $graph = resolve(PluginContributions::class)->graph();
        } catch (Throwable) {
            return [];
        }

        return match ($kind) {
            'plugin' => array_values(array_unique([
                ...array_keys($graph->pluginClasses),
                ...$graph->order,
                ...array_values($graph->operationOwners),
                ...array_values($graph->deliveryOwners),
            ])),
            'consumer' => array_keys($graph->deliveries),
            default => [],
        };
    }

    private static function outcome(SignalName $signal, string $raw): ?string
    {
        $direct = MetricOutcome::tryFrom($raw);

        if ($direct instanceof MetricOutcome) {
            return $direct->value;
        }

        return match ($signal) {
            SignalName::SendOutcome, SignalName::RecoveryFail, SignalName::Operation => MetricOutcome::fromReceipt($raw)->value,
            SignalName::DeliveryOutcome, SignalName::Dlq => MetricOutcome::fromDeliveryStatus($raw)->value,
            default => null,
        };
    }
}
