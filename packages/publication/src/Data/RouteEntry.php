<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

final readonly class RouteEntry
{
    public int $releaseNo;

    public int $generation;

    public function __construct(
        public string $siteId,
        public string $locale,
        ?int $generation = null,
        public string $normalizedPath = '/',
        public string $owner = '',
        public string $target = '',
        public string $kind = 'canonical',
        public bool $indexable = false,
        ?int $releaseNo = null,
    ) {
        $resolved = $releaseNo ?? $generation ?? 1;
        $this->releaseNo = $resolved;
        $this->generation = $resolved;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'siteId' => $this->siteId,
            'releaseNo' => $this->releaseNo,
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
        $rawRel = $row['releaseNo'] ?? $row['release_no'] ?? $row['generation'] ?? 0;

        return new self(
            siteId: is_string($row['siteId'] ?? null) ? $row['siteId'] : (is_string($row['site_id'] ?? null) ? $row['site_id'] : ''),
            locale: is_string($row['locale'] ?? null) ? $row['locale'] : '',
            normalizedPath: is_string($row['normalized_path'] ?? null) ? $row['normalized_path'] : (is_string($row['normalizedPath'] ?? null) ? $row['normalizedPath'] : '/'),
            owner: is_string($row['owner'] ?? null) ? $row['owner'] : '',
            target: is_string($row['target'] ?? null) ? $row['target'] : '',
            kind: is_string($row['kind'] ?? null) ? $row['kind'] : 'canonical',
            indexable: (bool) ($row['indexable'] ?? false),
            releaseNo: is_int($rawRel) || is_string($rawRel) ? (int) $rawRel : 0,
        );
    }
}
