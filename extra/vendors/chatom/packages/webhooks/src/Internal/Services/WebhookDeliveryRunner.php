<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Enums\Internal\WebhookDeliveryStatus;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use Chatom\Webhooks\Internal\Support\StoredValue;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Packman\Attributes\Internal;
use Throwable;

/**
 * Coordinates one webhook delivery lifecycle: circuit-breaker deferral, attempt lease,
 * policy/egress checks, payload building, HTTP transmission, outcome acknowledgement,
 * and endpoint failure penalization.
 */
#[Internal]
final readonly class WebhookDeliveryRunner
{
    public function __construct(
        private SpaceDefinitions $spaces,
        private WebhookCircuitBreaker $breaker,
        private WebhookDeliveryAttempt $attempts,
        private DeliveryGate $gate,
        private WebhookDeliveryPolicy $policy,
        private WebhookPayloadBuilder $payloadBuilder,
        private WebhookHttpClient $httpClient,
    ) {}

    public function deliver(string $deliveryId, SpaceId $space): void
    {
        $delivery = $this->resolveDelivery($deliveryId, $space);

        if (! $delivery instanceof WebhookDelivery || $this->isTerminal($delivery)) {
            return;
        }

        $endpoint = WebhookStorage::endpoint($this->spaces->get($space))
            ->newQuery()->find($delivery->endpoint_id);

        if (! $endpoint instanceof WebhookEndpoint) {
            return;
        }

        $endpointId = StoredValue::string($endpoint->getKey());

        if ($this->breaker->isOpen($space, $endpointId)) {
            $delivery->newQuery()
                ->whereKey($delivery->getKey())
                ->whereIn('status', WebhookDeliveryStatus::values(WebhookDeliveryStatus::Pending, WebhookDeliveryStatus::Retryable, WebhookDeliveryStatus::Failed))
                ->update([
                    'next_retry_at' => now()->addSeconds(WebhookCircuitBreaker::COOLDOWN_SECONDS),
                    'updated_at' => now(),
                ]);

            return;
        }

        $token = $this->attempts->claim(delivery: $delivery);

        if ($token === null) {
            return;
        }

        $denial = $this->gate->denial(delivery: $delivery, endpoint: $endpoint);

        if ($denial !== null) {
            $this->attempts->suppress(delivery: $delivery, token: $token, reason: $denial);

            return;
        }

        try {
            $body = $this->payloadBuilder->build(delivery: $delivery, endpoint: $endpoint, space: $space);
        } catch (Throwable) {
            // A stored payload that cannot be projected is not a transport attempt. Fence its
            // terminal outcome now rather than repeatedly reclaiming the same poisoned payload.
            $this->attempts->suppress(delivery: $delivery, token: $token, reason: 'payload_invalid');

            return;
        }

        if (strlen($body) > $this->policy->maxBodyBytes) {
            $this->attempts->suppress(delivery: $delivery, token: $token, reason: 'payload_too_large');

            return;
        }

        $decision = $this->gate->egress(endpoint: $endpoint);

        if (! $decision->allowed || $decision->url === null) {
            $this->attempts->suppress(
                delivery: $delivery,
                token: $token,
                reason: $decision->reason ?? 'address_denied',
            );

            return;
        }

        try {
            $response = $this->httpClient->send(
                delivery: $delivery,
                endpoint: $endpoint,
                space: $space,
                body: $body,
                decision: $decision,
            );
        } catch (Throwable) {
            $this->breaker->recordFailure($space, $endpointId);
            $recorded = $this->attempts->ackFailure(
                delivery: $delivery,
                token: $token,
                failureClass: 'transport',
                error: 'webhook_transport_failed',
            );

            if ($recorded) {
                $this->penalizeIfDead(delivery: $delivery, endpoint: $endpoint);
            }

            return;
        }

        if ($response instanceof EgressDecision) {
            $this->attempts->suppress(
                delivery: $delivery,
                token: $token,
                reason: $response->reason ?? 'redirect_denied',
            );

            return;
        }

        if ($response->successful()) {
            $this->breaker->recordSuccess($space, $endpointId);
            $recorded = $this->attempts->ackSuccess(delivery: $delivery, token: $token);

            if ($recorded && ($endpoint->failure_count > 0
                || $endpoint->last_triggered_at === null
                || $endpoint->last_triggered_at->lt(now()->subSeconds(60)))
            ) {
                $endpoint->newQuery()->whereKey($endpoint->getKey())->update([
                    'last_triggered_at' => now(),
                    'failure_count' => 0,
                ]);
            }

            return;
        }

        if ($response->status() === 429 || $response->status() >= 500) {
            $this->breaker->recordFailure($space, $endpointId);
        }

        $recorded = $this->attempts->ackFailure(
            delivery: $delivery,
            token: $token,
            failureClass: 'http',
            error: "HTTP {$response->status()}",
        );

        if ($recorded) {
            $this->penalizeIfDead(delivery: $delivery, endpoint: $endpoint);
        }
    }

    private function penalizeIfDead(WebhookDelivery $delivery, WebhookEndpoint $endpoint): void
    {
        $delivery->refresh();

        if ($delivery->status === WebhookDeliveryStatus::Dead->value) {
            $this->penalizeEndpoint(endpoint: $endpoint);
        }
    }

    private function penalizeEndpoint(WebhookEndpoint $endpoint): void
    {
        $key = $endpoint->getKey();

        // Never write is_active true: a disable or revoke that landed after this read must stay off.
        if ($endpoint->newQuery()->whereKey($key)->increment('failure_count') === 0) {
            return;
        }

        $endpoint->newQuery()->whereKey($key)
            ->where('failure_count', '>=', $this->policy->disableAfterFailures)
            ->update(['is_active' => false]);
    }

    private function isTerminal(WebhookDelivery $delivery): bool
    {
        return in_array(
            $delivery->status,
            WebhookDeliveryStatus::values(
                WebhookDeliveryStatus::Delivered,
                WebhookDeliveryStatus::Dead,
                WebhookDeliveryStatus::Suppressed,
            ),
            true,
        );
    }

    private function resolveDelivery(string $deliveryId, SpaceId $space): ?WebhookDelivery
    {
        return WebhookStorage::delivery($this->spaces->get($space))
            ->newQuery()->find($deliveryId);
    }
}
