<?php

declare(strict_types=1);

namespace FlexCMS\Content\Documents;

final readonly class ReferenceEntry
{
    /** @param array<string, mixed> $location */
    public function __construct(
        public string $sourceKey,
        public array $location,
        public string $fieldId,
        public string $kind,
        public string $target,
        public int $ordinal,
    ) {}

    public function locationJson(): string
    {
        return json_encode($this->location, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Canonical comparison key preserving multiplicity (excludes ordinal so multiset diffs
     * compare exact occurrences without relying on ordinal shift).
     */
    public function multisetTuple(): string
    {
        return implode("\x1f", [
            $this->kind,
            $this->target,
            $this->locationJson(),
            $this->fieldId,
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'sourceKey' => $this->sourceKey,
            'ordinal' => $this->ordinal,
            'kind' => $this->kind,
            'target' => $this->target,
            'location' => $this->location,
            'fieldId' => $this->fieldId,
        ];
    }
}
