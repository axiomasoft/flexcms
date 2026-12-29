<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Plugin;

use Chatom\Diagnostics\Contracts\ConnectionIndependentHealthCheck;
use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Spaces\Space;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use Packman\Attributes\Internal;

/** Webhook worker settings check; reads configuration only, so it also runs when the space connection fails. */
#[Internal]
final readonly class WebhookWorkerDoctorSlice implements ConnectionIndependentHealthCheck
{
    public function __construct(private WebhookDeliveryPolicy $policy) {}

    public function code(): string
    {
        return 'chatom.webhooks.worker';
    }

    public function slice(Space $space): array
    {
        $timeout = $this->policy->timeout;
        $lease = $this->policy->leaseSeconds;
        $findings = [];

        if ($timeout < 1 || $lease <= $timeout) {
            $findings[] = new DoctorFinding(
                code: 'DOC-WORKER-001',
                severity: Severity::Error,
                slice: 'DOC-WORKER',
                message: 'Webhook lease_seconds does not outlive timeout.',
                remediation: 'Set chatom-webhooks.lease_seconds greater than chatom-webhooks.timeout.',
            );
        }

        return [$findings, ['timeout' => $timeout, 'lease_seconds' => $lease]];
    }
}
