<?php

declare(strict_types=1);

namespace Studio\Pickup\Queries;

use FlexCMS\Sites\SiteScope;

/**
 * Immutable editorial snapshot of a pickup-point collection captured at a point in time
 * (e.g. revision r7 / generation g41). Separated from public DTO PointList.
 */
final readonly class RecordSnapshot
{
    /**
     * @param  ?array{id: string, title: string, version: int}  $city
     * @param  list<array<string, mixed>>  $items
     */
    public function __construct(
        public string $revision,
        public string $installationId,
        public string $siteId,
        public string $locale,
        public int $schemaVersion,
        public CollectionKey $collectionKey,
        public ?array $city,
        public array $items,
        public string $sourceDigest,
    ) {}

    /**
     * Loads a fixture snapshot (such as v1 r7) bound to a specific SiteScope for reproducible tests.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromFixtureArray(SiteScope $scope, array $data): self
    {
        $col = $data['collection'] ?? [];
        $key = new CollectionKey(
            cityId: (string) ($col['cityId'] ?? ''),
            limit: (int) ($col['limit'] ?? 12),
            afterId: isset($col['afterId']) && is_string($col['afterId']) ? $col['afterId'] : null,
            schemaVersion: (int) ($data['schemaVersion'] ?? 1),
        );
        $city = is_array($data['city'] ?? null) ? [
            'id' => (string) $data['city']['id'],
            'title' => (string) $data['city']['title'],
            'version' => (int) $data['city']['version'],
        ] : null;
        /** @var list<array<string, mixed>> $items */
        $items = array_values($data['items'] ?? []);

        $digest = self::computeDigest($scope, $key, $city, $items);

        return new self(
            revision: (string) ($data['revision'] ?? 'r7'),
            installationId: $scope->installationId,
            siteId: $scope->siteId,
            locale: $scope->locale,
            schemaVersion: (int) ($data['schemaVersion'] ?? 1),
            collectionKey: $key,
            city: $city,
            items: $items,
            sourceDigest: $digest,
        );
    }

    /**
     * @param  ?array{id: string, title: string, version: int}  $city
     * @param  list<array<string, mixed>>  $items
     */
    public static function computeDigest(SiteScope $scope, CollectionKey $key, ?array $city, array $items): string
    {
        $canonical = [
            'city' => $city,
            'collection' => $key->toArray(),
            'installationId' => $scope->installationId,
            'items' => $items,
            'locale' => $scope->locale,
            'siteId' => $scope->siteId,
        ];

        return hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'revision' => $this->revision,
            'installationId' => $this->installationId,
            'siteId' => $this->siteId,
            'locale' => $this->locale,
            'schemaVersion' => $this->schemaVersion,
            'collection' => $this->collectionKey->toArray(),
            'city' => $this->city,
            'items' => $this->items,
            'sourceDigest' => $this->sourceDigest,
        ];
    }
}
