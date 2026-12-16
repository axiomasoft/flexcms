<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

final readonly class RouteEntry
{
    public function __construct(
        public string $siteId,
        public string $locale,
        public int $generation,
        public string $normalizedPath,
        public string $owner,
        public string $target,
        public string $kind,
        public bool $indexable,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'siteId' => $this->siteId,
            'generation' => $this->generation,
            'locale' => $this->locale,
            'normalized_path' => $this->normalizedPath,
            'target' => $this->target,
            'kind' => $this->kind,
            'indexable' => $this->indexable,
            'owner' => $this->owner,
        ];
    }

    /** @param array<string, mixed> $row */
    public static function fromArray(array $row): self
    {
        return new self(
            siteId: (string) $row['siteId'],
            locale: (string) $row['locale'],
            generation: (int) $row['generation'],
            normalizedPath: (string) $row['normalized_path'],
            owner: (string) $row['owner'],
            target: (string) $row['target'],
            kind: (string) $row['kind'],
            indexable: (bool) $row['indexable'],
        );
    }
}
