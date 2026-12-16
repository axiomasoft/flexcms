<?php

declare(strict_types=1);

namespace Studio\Pickup\Commands;

use Studio\Pickup\Contracts\DistrictDirectory;
use Studio\Pickup\Contracts\DistrictResolution;

/**
 * Deterministic district resolution directory keyed by exact address/linked key or prefix rules.
 * Never invents empty strings; explicitly classifies ambiguous and unresolved inputs.
 */
final readonly class MapDistrictDirectory implements DistrictDirectory
{
    /**
     * @param  array<string, string>  $exactAddressMap  "cityId|address" => district
     * @param  array<string, list<string>>  $ambiguousAddresses  "cityId|address" => candidate districts
     * @param  array<string, string>  $prefixMap  address prefix => district
     * @param  array<string, string>  $linkedMap  "provider:code" => district
     */
    public function __construct(
        private array $exactAddressMap = [],
        private array $ambiguousAddresses = [],
        private array $prefixMap = [],
        private array $linkedMap = [],
        private string $version = 'dir-v1',
    ) {}

    public function resolve(string $cityId, ?string $address, ?string $provider, ?string $pointCode): DistrictResolution
    {
        if ($provider !== null && $pointCode !== null) {
            $linkKey = $provider.':'.$pointCode;
            if (isset($this->linkedMap[$linkKey])) {
                return DistrictResolution::resolved($this->linkedMap[$linkKey]);
            }

            return DistrictResolution::unresolved("unresolved_linked_point:{$linkKey}");
        }

        if ($address === null || trim($address) === '') {
            return DistrictResolution::unresolved('empty_address');
        }

        $normAddr = trim($address);
        $key = $cityId.'|'.$normAddr;

        if (isset($this->ambiguousAddresses[$key])) {
            return DistrictResolution::ambiguous(
                'ambiguous_directory_match',
                $this->ambiguousAddresses[$key],
            );
        }

        if (isset($this->exactAddressMap[$key])) {
            return DistrictResolution::resolved($this->exactAddressMap[$key]);
        }

        foreach ($this->prefixMap as $prefix => $district) {
            if (str_starts_with($normAddr, $prefix)) {
                return DistrictResolution::resolved($district);
            }
        }

        return DistrictResolution::unresolved('unresolved_address');
    }

    public function digest(): string
    {
        $exact = $this->exactAddressMap;
        $ambig = $this->ambiguousAddresses;
        $prefix = $this->prefixMap;
        $linked = $this->linkedMap;
        ksort($exact, SORT_STRING);
        ksort($ambig, SORT_STRING);
        ksort($prefix, SORT_STRING);
        ksort($linked, SORT_STRING);

        return hash('sha256', json_encode([
            'ambiguous' => $ambig,
            'exact' => $exact,
            'linked' => $linked,
            'prefix' => $prefix,
            'version' => $this->version,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
