<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Webhooks\Enums\Internal\DeliveryScope;
use Chatom\Webhooks\Enums\Internal\SuppressionReason;
use Chatom\Webhooks\Internal\Settings\EgressProfile;
use Chatom\Webhooks\Internal\Settings\EgressProfiles;
use Chatom\Webhooks\Internal\Support\StoredValue;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Packman\Attributes\Internal;

/**
 * Rechecks the current endpoint before any HTTP attempt. A revision, disable,
 * revocation, or scope change suppresses the snapshotted delivery.
 */
#[Internal]
final readonly class DeliveryGate
{
    public function __construct(
        private WebhookEgress $egress,
        private EgressProfiles $policy,
    ) {}

    public function denial(WebhookDelivery $delivery, WebhookEndpoint $endpoint): ?string
    {
        if ($endpoint->revoked_at !== null) {
            return SuppressionReason::EndpointRevoked->value;
        }

        if (! $endpoint->is_active) {
            return SuppressionReason::EndpointDisabled->value;
        }

        $snapshot = $delivery->destination_revision;
        $current = StoredValue::string($endpoint->getKey()).':'.($endpoint->revision ?? 1);

        if (is_string($snapshot) && $snapshot !== '' && $snapshot !== $current) {
            return SuppressionReason::DestinationRevised->value;
        }

        if (! in_array($delivery->event, $endpoint->events, true)) {
            return SuppressionReason::EventUnsubscribed->value;
        }

        if (! $this->scopeAllows($endpoint)) {
            return SuppressionReason::ScopeDenied->value;
        }

        return null;
    }

    public function scopeAllows(WebhookEndpoint $endpoint): bool
    {
        $scope = ($endpoint->delivery_scope ?? DeliveryScope::Storage->value);

        if ($scope === DeliveryScope::TrustedGlobal->value) {
            return $this->finiteAllowlist($endpoint->scope_allowlist) !== [];
        }

        return ! $endpoint->allow_cross_scope;
    }

    /**
     * @return list<string>
     */
    public function finiteAllowlist(mixed $raw): array
    {
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        $ids = [];

        foreach ($raw as $id) {
            if (! is_string($id) || $id === '' || $id === '*' || str_contains($id, '*')) {
                return [];
            }

            $ids[] = $id;
        }

        return array_values(array_unique($ids));
    }

    public function egress(WebhookEndpoint $endpoint, ?string $url = null): EgressDecision
    {
        $profile = $this->policy->profile($endpoint->egress_profile);

        if (! $profile instanceof EgressProfile) {
            return EgressDecision::deny(SuppressionReason::EgressProfileUnknown->value);
        }

        if ($profile->name !== 'public' && (StoredValue::string($endpoint->delivery_scope) !== DeliveryScope::TrustedGlobal->value
            || $this->finiteAllowlist($endpoint->scope_allowlist) === [])) {
            return EgressDecision::deny(SuppressionReason::ScopeDenied->value);
        }

        return $this->egress->inspect(url: $url ?? $endpoint->url, profile: $profile);
    }
}
