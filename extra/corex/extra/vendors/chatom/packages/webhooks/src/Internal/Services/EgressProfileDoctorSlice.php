<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Spaces\Space;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Internal\Settings\EgressProfiles;
use Packman\Attributes\Internal;

#[Internal]
final readonly class EgressProfileDoctorSlice implements HealthCheck
{
    public function __construct(private EgressProfiles $policy, private DnsResolver $dns) {}

    public function code(): string
    {
        return 'DOC-EGRESS';
    }

    public function slice(Space $space): array
    {
        $findings = [];

        foreach ($this->policy->profiles as $profile) {
            foreach ($profile->hosts as $host) {
                $literal = EgressNetwork::normalize($host);
                $addresses = $literal !== null ? [$literal] : $this->dns->resolve($host);
                $valid = $addresses !== [] && ! in_array($host, EgressNetwork::ALWAYS_DENY_HOSTS, true);

                foreach ($addresses as $ip) {
                    $covered = false;

                    foreach ($profile->cidrs as $cidr) {
                        $covered = $covered || EgressNetwork::contains($cidr, $ip);
                    }

                    $valid = $valid && $covered && ! EgressNetwork::alwaysDenied($ip);
                }

                if (! $valid) {
                    $findings[] = new DoctorFinding(
                        code: 'DOC-EGRESS-001',
                        severity: Severity::Error,
                        slice: $this->code(),
                        message: 'Egress profile ['.$profile->name.'] has an unresolved or disallowed host.',
                        remediation: 'Check chatom-webhooks.egress.profiles and its DNS answers against allowed_private_cidrs.',
                    );
                }
            }
        }

        return [$findings, ['profile_count' => count($this->policy->profiles)]];
    }
}
