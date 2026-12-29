<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Enums\MetricOutcome;
use Chatom\Telemetry\Enums\SignalName;
use Chatom\Webhooks\Enums\Internal\SuppressionReason;
use Chatom\Webhooks\Enums\Internal\WebhookDeliveryStatus;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use Chatom\Webhooks\Internal\Support\StoredValue;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;

/**
 * Database-owned claim and fenced completion for one delivery row.
 * A stale token updates nothing.
 */
#[Internal]
final readonly class WebhookDeliveryAttempt
{
    public function __construct(
        private SignalRecorder $signals,
        private WebhookDeliveryPolicy $policy,
    ) {}

    public function claim(WebhookDelivery $delivery): ?string
    {
        $token = Str::random(32);
        $now = now();
        $maxAttempts = $this->policy->maxAttempts;
        $due = static function (Builder $query) use ($now): void {
            $query->where(static function (Builder $ready) use ($now): void {
                $ready->whereIn('status', WebhookDeliveryStatus::values(WebhookDeliveryStatus::Pending, WebhookDeliveryStatus::Retryable, WebhookDeliveryStatus::Failed))
                    ->where('next_retry_at', '<=', $now);
            })->orWhere(static function (Builder $expired) use ($now): void {
                $expired->where('status', WebhookDeliveryStatus::Leased->value)
                    ->where('lease_expires_at', '<=', $now);
            });
        };

        $updated = $delivery->newQuery()->whereKey($delivery->getKey())->getQuery()
            ->where($due)
            ->where('attempts', '<', $maxAttempts)
            ->update([
                'status' => WebhookDeliveryStatus::Leased->value,
                'attempts' => DB::raw('attempts + 1'),
                'lease_token' => $token,
                'lease_expires_at' => $now->copy()->addSeconds($this->policy->leaseSeconds),
                'updated_at' => $now,
            ]);

        if ($updated === 1) {
            return $token;
        }

        $this->persistOutcome(
            delivery: $delivery,
            scope: static function (Builder $query) use ($due, $maxAttempts): void {
                $query->where($due)->where('attempts', '>=', $maxAttempts);
            },
            values: [
                'status' => WebhookDeliveryStatus::Dead->value,
                'next_retry_at' => null,
                'last_error' => 'webhook_attempts_exhausted',
            ],
        );

        return null;
    }

    public function ackSuccess(WebhookDelivery $delivery, string $token): bool
    {
        return $this->transition(
            delivery: $delivery,
            token: $token,
            values: [
                'status' => WebhookDeliveryStatus::Delivered->value,
                'next_retry_at' => null,
                'last_error' => null,
                'failure_class' => null,
            ],
        );
    }

    public function ackFailure(WebhookDelivery $delivery, string $token, string $failureClass, string $error): bool
    {
        $error = mb_substr($error, 0, 500);
        // The claim just incremented attempts on the writer. A replica can still be one attempt behind.
        $storedAttempts = $delivery->newQuery()->useWritePdo()->whereKey($delivery->getKey())->value('attempts');

        if ($storedAttempts === null) {
            return false;
        }
        $attempts = StoredValue::integer($storedAttempts);
        $exhausted = $attempts >= $this->policy->maxAttempts;

        return $this->transition(
            delivery: $delivery,
            token: $token,
            values: [
                'status' => ($exhausted ? WebhookDeliveryStatus::Dead : WebhookDeliveryStatus::Retryable)->value,
                'next_retry_at' => $exhausted ? null : now()->addSeconds($this->policy->backoffFor(attempt: $attempts)),
                'last_error' => $error,
                'failure_class' => $failureClass,
            ],
        );
    }

    public function suppress(WebhookDelivery $delivery, string $token, string $reason): bool
    {
        return $this->transition(
            delivery: $delivery,
            token: $token,
            values: [
                'status' => WebhookDeliveryStatus::Suppressed->value,
                'next_retry_at' => null,
                'last_error' => null,
                'failure_class' => $reason,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function transition(WebhookDelivery $delivery, string $token, array $values): bool
    {
        return $this->persistOutcome(
            delivery: $delivery,
            scope: static function (Builder $query) use ($token): void {
                $query->where('status', WebhookDeliveryStatus::Leased->value)
                    ->where('lease_token', $token);
            },
            values: $values,
        );
    }

    /**
     * @param  Closure(Builder): void  $scope
     * @param  array<string, mixed>  $values
     */
    private function persistOutcome(WebhookDelivery $delivery, Closure $scope, array $values): bool
    {
        $values['lease_token'] = null;
        $values['lease_expires_at'] = null;
        $values['updated_at'] = now();
        $query = $delivery->newQuery()->whereKey($delivery->getKey())->getQuery();
        $scope($query);
        $ok = $query->update($values) === 1;

        if ($ok) {
            $failureClass = $values['failure_class'] ?? null;
            $reason = is_string($failureClass) ? SuppressionReason::tryFrom($failureClass) : null;
            $labels = ['outcome' => MetricOutcome::fromDeliveryStatus(StoredValue::string($values['status']))->value];

            if ($reason instanceof SuppressionReason) {
                $labels['failure_class'] = $reason->value;
            }

            $this->signals->count(SignalName::DeliveryOutcome, 1, $labels);

            if (($values['status'] ?? null) === WebhookDeliveryStatus::Dead->value) {
                $this->signals->count(SignalName::Dlq, 1, $labels);
            }
        }

        return $ok;
    }
}
