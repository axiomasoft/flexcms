<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Sections;

use Chatom\Webhooks\Internal\Services\EgressNetwork;
use Chatom\Webhooks\Internal\Settings\EgressProfile;
use Chatom\Webhooks\Internal\Settings\EgressProfiles;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class EgressProfilesSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom-webhooks.egress';
    }

    public function settingsClass(): string
    {
        return EgressProfiles::class;
    }

    public function compile(ConfigReader $config): EgressProfiles
    {
        return new EgressProfiles(
            profiles: $config->each('profiles', static function (ConfigReader $entry, string $name): EgressProfile {
                if ($name === 'public' || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', $name) !== 1) {
                    $entry->fail('', 'requires a valid profile name other than public');
                }

                $cidrs = $entry->stringList('allowed_private_cidrs', [], doc: 'Private CIDRs permitted by this profile; no overlap with always-denied networks.');
                $hosts = $entry->stringList('allowed_hosts', [], doc: 'Exact private destination hosts; an empty list imposes only the CIDR restriction.');

                foreach ($cidrs as $cidr) {
                    if (! EgressNetwork::validCidr($cidr) || EgressNetwork::overlapsDeny($cidr)) {
                        $entry->fail('allowed_private_cidrs', 'invalid CIDR or overlap with an always-denied network');
                    }
                }

                $hosts = array_map(strtolower(...), $hosts);

                foreach ($hosts as $host) {
                    if ((filter_var($host, FILTER_VALIDATE_IP) === false && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false)
                        || str_contains($host, '*') || str_ends_with($host, '.') || in_array($host, EgressNetwork::ALWAYS_DENY_HOSTS, true)) {
                        $entry->fail('allowed_hosts', 'requires an exact host outside the always-denied host set');
                    }
                }

                return new EgressProfile($name, $cidrs, $hosts);
            }, doc: 'Named operator-managed private egress profiles; public is implicit and reserved.'),
        );
    }
}
