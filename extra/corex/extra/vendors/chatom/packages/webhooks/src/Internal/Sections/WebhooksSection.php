<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Sections;

use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use LogicException;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class WebhooksSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom-webhooks';
    }

    public function settingsClass(): string
    {
        return WebhookDeliveryPolicy::class;
    }

    public function compile(ConfigReader $config): WebhookDeliveryPolicy
    {
        $timeout = $config->int('timeout', 10, 1, 120, doc: 'HTTP timeout in seconds of one delivery request.');
        $lease = $config->int('lease_seconds', 40, 2, 3600, doc: 'Seconds a worker holds a delivery lease; must exceed timeout.');

        if ($lease <= $timeout) {
            $config->fail('lease_seconds', 'must be greater than timeout');
        }

        $backoff = $config->intList('backoff', [10, 30, 60, 300], 1, 86_400, doc: 'Retry delays in seconds by failed attempt; the last entry repeats.');

        if ($backoff === []) {
            $config->fail('backoff', 'must be a nonempty list');

            throw new LogicException('Invalid webhook retry backoff.');
        }

        return new WebhookDeliveryPolicy(
            timeout: $timeout,
            leaseSeconds: $lease,
            maxAttempts: $config->int('max_attempts', 5, 1, 100, doc: 'Delivery attempts before a delivery is marked dead.'),
            backoff: $backoff,
            disableAfterFailures: $config->int('disable_after_failures', 10, 1, 1000, doc: 'Consecutive endpoint failures that deactivate the endpoint.'),
            retentionDays: $config->int('retention_days', 30, 1, 3650, doc: 'Days before dispatched outbox rows and terminal deliveries are pruned.'),
            replayWindowSeconds: $config->int('replay_window_seconds', 300, 1, 3600, doc: 'Accepted signature timestamp skew in seconds.'),
            rotationWindowSeconds: $config->int('rotation_window_seconds', 86_400, 60, 2_592_000, doc: 'Seconds the previous signing secret stays valid after rotation.'),
            maxRedirects: $config->int('max_redirects', 0, 0, 10, doc: 'Same-origin 307/308 redirects followed per delivery; 0 follows none.'),
            maxBodyBytes: $config->int('max_body_bytes', 262_144, 1024, 16_777_216, doc: 'Largest request body sent; larger deliveries are suppressed as payload_too_large.'),
        );
    }
}
