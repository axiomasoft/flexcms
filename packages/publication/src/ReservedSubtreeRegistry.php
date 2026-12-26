<?php

declare(strict_types=1);

namespace FlexCMS\Publication;

use FlexCMS\Publication\Contracts\ReservedSubtreeContributor;

/**
 * Registry of reserved URL subtrees contributed by installed modules.
 */
final class ReservedSubtreeRegistry
{
    /** @var list<ReservedSubtreeContributor> */
    private array $contributors = [];

    public function register(ReservedSubtreeContributor $contributor): void
    {
        $this->contributors[] = $contributor;
    }

    /** @return list<string> */
    public function all(): array
    {
        $subtrees = [];
        foreach ($this->contributors as $contributor) {
            foreach ($contributor->reservedSubtrees() as $prefix) {
                if (is_string($prefix) && $prefix !== '') {
                    $subtrees[$prefix] = true;
                }
            }
        }

        $result = array_keys($subtrees);
        sort($result, SORT_STRING);

        return $result;
    }
}
