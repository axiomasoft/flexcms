<?php

declare(strict_types=1);

namespace FlexCMS\Content\Documents;

final readonly class ReferenceSet
{
    /** @param list<ReferenceEntry> $entries */
    public function __construct(
        public array $entries = [],
    ) {}

    public function count(): int
    {
        return count($this->entries);
    }

    /**
     * Deterministic multiset comparison preserving multiplicity and exact order of sorted tuples.
     *
     * @return array{equal: bool, missingInOther: list<string>, extraInOther: list<string>}
     */
    public function diffMultiset(self $other): array
    {
        $left = $this->multisetCounts();
        $right = $other->multisetCounts();

        $missing = [];
        $extra = [];

        $keys = array_unique([...array_keys($left), ...array_keys($right)]);
        sort($keys, SORT_STRING);

        foreach ($keys as $tuple) {
            $l = $left[$tuple] ?? 0;
            $r = $right[$tuple] ?? 0;
            if ($l > $r) {
                for ($i = 0; $i < ($l - $r); $i++) {
                    $missing[] = $tuple;
                }
            } elseif ($r > $l) {
                for ($i = 0; $i < ($r - $l); $i++) {
                    $extra[] = $tuple;
                }
            }
        }

        return [
            'equal' => $missing === [] && $extra === [],
            'missingInOther' => $missing,
            'extraInOther' => $extra,
        ];
    }

    public function equalsMultiset(self $other): bool
    {
        return $this->diffMultiset($other)['equal'];
    }

    /** @return array<string, int> */
    private function multisetCounts(): array
    {
        $counts = [];
        foreach ($this->entries as $entry) {
            $tuple = $entry->multisetTuple();
            $counts[$tuple] = ($counts[$tuple] ?? 0) + 1;
        }
        ksort($counts, SORT_STRING);

        return $counts;
    }

    /** @return list<array<string, mixed>> */
    public function toArray(): array
    {
        return array_map(static fn (ReferenceEntry $e): array => $e->toArray(), $this->entries);
    }
}
