<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Commands;

use Examples\PickupDemo\Contracts\DistrictDirectory;
use Examples\PickupDemo\Contracts\DistrictResolution;

/**
 * Deterministic district resolution directory keyed by exact address/linked key or prefix rules.
 * Prefix rules are always evaluated longest-prefix-first (with lexicographical tie-breaking)
 * so both resolve() and digest() are invariant to constructor array ordering.
 * Never invents empty strings; explicitly classifies ambiguous and unresolved inputs.
 */
final readonly class MapDistrictDirectory implements DistrictDirectory
{
    /** @var array<string, string> Sorted longest-prefix-first, then byte-ascending */
    private array $orderedPrefixMap;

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
    ) {
        $sorted = $this->prefixMap;
        uksort($sorted, static function (string $a, string $b): int {
            $lenDiff = mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8');
            if ($lenDiff !== 0) {
                return $lenDiff;
            }

            return strcmp($a, $b);
        });
        $this->orderedPrefixMap = $sorted;
    }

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

        foreach ($this->orderedPrefixMap as $prefix => $district) {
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
        $linked = $this->linkedMap;
        ksort($exact, SORT_STRING);
        ksort($ambig, SORT_STRING);
        ksort($linked, SORT_STRING);

        $orderedPrefixes = [];
        foreach ($this->orderedPrefixMap as $prefix => $district) {
            $orderedPrefixes[] = [$prefix, $district];
        }

        return hash('sha256', json_encode([
            'ambiguous' => $ambig,
            'exact' => $exact,
            'linked' => $linked,
            'prefixOrder' => $orderedPrefixes,
            'prefixStrategy' => 'longest_first',
            'version' => $this->version,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
