<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Packman\Attributes\Internal;

/**
 * Live resolver used outside tests. Delivery tests replace the contract binding.
 */
#[Internal]
final class SystemDnsResolver implements DnsResolver
{
    public function resolve(string $host): array
    {
        $addresses = [];
        $v4 = @gethostbynamel($host);

        if (is_array($v4)) {
            foreach ($v4 as $ip) {
                $addresses[] = $ip;
            }
        }

        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_AAAA);

            if (is_array($records)) {
                foreach ($records as $record) {
                    if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                        $addresses[] = $record['ipv6'];
                    }
                }
            }
        }

        return array_values(array_unique($addresses));
    }
}
