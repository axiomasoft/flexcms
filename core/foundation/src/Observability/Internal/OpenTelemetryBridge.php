<?php

declare(strict_types=1);

namespace Flex\Foundation\Observability\Internal;

use Closure;
use Error;
use Flex\Foundation\Observability\Contracts\TracePropagation;
use Flex\Foundation\Observability\Data\OperationContext;
use Packman\Attributes\Internal;
use Throwable;

/**
 * Optional OpenTelemetry adapter. SDK type names stay in this class.
 *
 * Messaging Development semantic conventions are pinned; an SDK upgrade does
 * not change the schema URL by itself.
 *
 * Account, workspace, actor and operation ids are not metric labels.
 */
#[Internal]
final readonly class OpenTelemetryBridge implements TracePropagation
{
    public const string SEMCONV_SCHEMA_URL = 'https://opentelemetry.io/schemas/1.32.0';

    private const string PROPAGATOR_CLASS = 'OpenTelemetry\\API\\Trace\\Propagation\\TraceContextPropagator';

    private const string SPAN_CLASS = 'OpenTelemetry\\API\\Trace\\Span';

    private const string SPAN_KIND_CLASS = 'OpenTelemetry\\API\\Trace\\SpanKind';

    public function __construct(
        private ?object $tracer = null,
        private ?object $meter = null,
    ) {}

    /**
     * @param  array<string, scalar|null>  $metadata
     * @return array<string, scalar|null>
     */
    public function inject(array $metadata): array
    {
        if ($this->tracer === null || ! class_exists(self::PROPAGATOR_CLASS)) {
            return $metadata;
        }

        try {
            /** @var array<string, mixed> $carrier */
            $carrier = [];
            $propagator = $this->staticCall(self::PROPAGATOR_CLASS, 'getInstance');
            if (! is_object($propagator) || ! method_exists($propagator, 'inject')) {
                return $metadata;
            }
            $propagator->inject($carrier);

            foreach (['traceparent', 'tracestate'] as $key) {
                $value = $carrier[$key] ?? null;

                if (is_string($value) && self::carrierValue(key: $key, value: $value)) {
                    $metadata[$key] = $value;
                }
            }
        } catch (Throwable) {
            return $metadata;
        }

        return $metadata;
    }

    /**
     * @template T
     *
     * @param  array<string, scalar|null>  $metadata
     * @param  Closure(): T  $work
     * @return T
     */
    public function linkedConsumer(array $metadata, OperationContext $operation, Closure $work): mixed
    {
        if ($this->tracer === null) {
            return $work();
        }

        $scope = null;

        try {
            $span = $this->consumerSpan(metadata: $metadata, operation: $operation);

            if (is_object($span) && method_exists($span, 'activate')) {
                $scope = $span->activate();
            }
        } catch (Throwable) {
            $span = null;
        }

        try {
            return $work();
        } finally {
            if (is_object($scope) && method_exists($scope, 'detach')) {
                $scope->detach();
            }

            if (is_object($span) && method_exists($span, 'end')) {
                $span->end();
            }
        }
    }

    /**
     * Aggregate delivery gauges only. The per-contract map is not a label.
     */
    public function exportDeliveryHealth(
        ?int $oldestPendingSeconds,
        int $pending,
        int $publishing,
        int $dead,
        int $maxAttempts,
    ): void {
        if ($this->meter === null) {
            return;
        }

        $readings = [
            'corex.messaging.outbox.oldest_pending.seconds' => $oldestPendingSeconds ?? 0,
            'corex.messaging.outbox.pending' => $pending,
            'corex.messaging.outbox.publishing' => $publishing,
            'corex.messaging.outbox.dead' => $dead,
            'corex.messaging.outbox.max_attempts' => $maxAttempts,
        ];

        foreach ($readings as $name => $value) {
            $gauge = $this->call($this->meter, 'createGauge', $name, null, null, ['schema_url' => self::SEMCONV_SCHEMA_URL]);

            if (is_object($gauge)) {
                $this->call($gauge, 'record', $value);
            }
        }
    }

    private function call(object $target, string $method, mixed ...$arguments): mixed
    {
        if (! method_exists($target, $method)) {
            return null;
        }

        $callback = [$target, $method];

        if (! is_callable($callback)) {
            throw new Error("Method {$method} is not accessible.");
        }

        return $callback(...$arguments);
    }

    private function staticCall(string $class, string $method, mixed ...$arguments): mixed
    {
        if (! class_exists($class) || ! method_exists($class, $method)) {
            return null;
        }

        $callback = [$class, $method];
        if (! is_callable($callback)) {
            throw new Error("Method {$class}::{$method} is not accessible.");
        }

        return $callback(...$arguments);
    }

    /**
     * @param  array<string, scalar|null>  $metadata
     */
    private function consumerSpan(array $metadata, OperationContext $operation): ?object
    {
        if (! is_object($this->tracer)) {
            return null;
        }

        $builder = $this->call($this->tracer, 'spanBuilder', $operation->operation);

        if (! is_object($builder)) {
            return null;
        }
        $carrier = [];
        foreach (['traceparent', 'tracestate'] as $key) {
            $value = $metadata[$key] ?? null;

            if (is_string($value) && self::carrierValue(key: $key, value: $value)) {
                $carrier[$key] = $value;
            }
        }

        if ($carrier !== [] && class_exists(self::PROPAGATOR_CLASS) && class_exists(self::SPAN_CLASS)) {
            $propagator = $this->staticCall(self::PROPAGATOR_CLASS, 'getInstance');
            $extracted = is_object($propagator) ? $this->call($propagator, 'extract', $carrier) : null;
            $span = $extracted !== null ? $this->staticCall(self::SPAN_CLASS, 'fromContext', $extracted) : null;
            $remote = is_object($span) ? $this->call($span, 'getContext') : null;

            if (is_object($remote) && $this->call($remote, 'isValid') === true) {
                $linked = $this->call($builder, 'addLink', $remote);

                if (is_object($linked)) {
                    $builder = $linked;
                }
            }
        }

        $kindConst = self::SPAN_KIND_CLASS.'::KIND_CONSUMER';
        if (defined($kindConst)) {
            $kinded = $this->call($builder, 'setSpanKind', constant($kindConst));

            if (is_object($kinded)) {
                $builder = $kinded;
            }
        }

        $span = $this->call($builder, 'startSpan');

        return is_object($span) ? $span : null;
    }

    private static function carrierValue(string $key, string $value): bool
    {
        if ($key === 'traceparent') {
            return preg_match('/\\A[0-9a-f]{2}-[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{2}\\z/', $value) === 1;
        }

        return $key === 'tracestate' && $value !== '' && strlen($value) <= 512 && preg_match('/[\\x00-\\x1f\\x7f]/', $value) !== 1;
    }
}
