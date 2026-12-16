<?php

declare(strict_types=1);

namespace Studio\Pickup\Queries;

use FlexCMS\Sites\SiteScope;
use Studio\Pickup\Exceptions\PickupDomainException;

/**
 * Published, confirmed immutable snapshot of a pickup-point collection (e.g. revision r7 / generation g41).
 * Strictly distinct from editorial draft `RecordSnapshot` returned by `PreparePointSnapshot`.
 * Guest `ListPickupPoints` reads ONLY `ConfirmedSnapshot` instances.
 */
final readonly class ConfirmedSnapshot
{
    /**
     * @param  ?array{id: string, title: string, version: int}  $city
     * @param  list<array<string, mixed>>  $items
     */
    public function __construct(
        public string $revision,
        public string $generation,
        public string $confirmedBy,
        public string $installationId,
        public string $siteId,
        public string $locale,
        public int $schemaVersion,
        public CollectionKey $collectionKey,
        public ?array $city,
        public array $items,
        public string $sourceDigest,
    ) {
        if (trim($this->revision) === '' || strtolower(trim($this->revision)) === 'draft') {
            throw new PickupDomainException(
                'unconfirmed_snapshot',
                "ConfirmedSnapshot requires a published non-draft revision, got '{$this->revision}'.",
                409,
            );
        }
        if (trim($this->generation) === '' || trim($this->confirmedBy) === '') {
            throw new PickupDomainException(
                'unconfirmed_snapshot',
                'ConfirmedSnapshot requires non-empty generation and confirmedBy publisher metadata.',
                409,
            );
        }
    }

    /**
     * Promotes an editorial `RecordSnapshot` into a `ConfirmedSnapshot` ONLY when
     * `ConfirmPointSnapshot` returned `unchanged` matching the exact source digest.
     */
    public static function fromConfirmedRecord(
        RecordSnapshot $draft,
        SnapshotCheck $check,
        string $revision,
        string $generation,
        string $confirmedBy,
    ): self {
        if ($check->status !== SnapshotCheck::STATUS_UNCHANGED
            || $check->actualDigest === null
            || ! hash_equals($draft->sourceDigest, $check->actualDigest)) {
            throw new PickupDomainException(
                'snapshot_not_confirmed',
                "Cannot promote snapshot: confirmation status is '{$check->status}'.",
                409,
                ['status' => $check->status, 'reason' => $check->reason],
            );
        }

        return new self(
            revision: $revision,
            generation: $generation,
            confirmedBy: $confirmedBy,
            installationId: $draft->installationId,
            siteId: $draft->siteId,
            locale: $draft->locale,
            schemaVersion: $draft->schemaVersion,
            collectionKey: $draft->collectionKey,
            city: $draft->city,
            items: $draft->items,
            sourceDigest: $draft->sourceDigest,
        );
    }

    /**
     * Loads a confirmed fixture snapshot (such as v1 r7 / g41) bound to a specific SiteScope.
     * Rejects unconfirmed / draft fixtures fail-closed.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromFixtureArray(SiteScope $scope, array $data): self
    {
        if (($data['confirmed'] ?? false) !== true) {
            throw new PickupDomainException(
                'unconfirmed_snapshot',
                'Snapshot fixture must explicitly declare confirmed=true.',
                409,
            );
        }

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

        $digest = RecordSnapshot::computeDigest($scope, $key, $city, $items);

        return new self(
            revision: (string) ($data['revision'] ?? ''),
            generation: (string) ($data['generation'] ?? ''),
            confirmedBy: (string) ($data['confirmedBy'] ?? ''),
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

    public function verifyDigest(SiteScope $scope): bool
    {
        $recomputed = RecordSnapshot::computeDigest($scope, $this->collectionKey, $this->city, $this->items);

        return hash_equals($this->sourceDigest, $recomputed);
    }
}
