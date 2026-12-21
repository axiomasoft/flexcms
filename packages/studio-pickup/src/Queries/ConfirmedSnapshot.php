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

        return self::buildFromPayload(
            scope: $scope,
            data: $data,
            revision: (string) ($data['revision'] ?? ''),
            generation: (string) ($data['generation'] ?? ''),
            confirmedBy: (string) ($data['confirmedBy'] ?? ''),
        );
    }

    /**
     * Loads an unmodified historical published snapshot (such as legacy v1 r7/g41 without inline
     * `confirmed`/`confirmedBy` fields) using trusted historical publication metadata.
     *
     * Fails closed on empty context, draft revision, explicit `confirmed !== true`, foreign site/locale,
     * mismatched revision/generation/authority, or malformed payload.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromHistoricalArchive(
        SiteScope $scope,
        array $data,
        string $trustedSiteId,
        string $trustedRevision,
        string $trustedGeneration,
        string $authority,
    ): self {
        if (trim($trustedSiteId) === ''
            || trim($trustedRevision) === ''
            || trim($trustedGeneration) === ''
            || trim($authority) === '') {
            throw new PickupDomainException(
                'invalid_historical_context',
                'Historical snapshot loading requires non-empty siteId, revision, generation, and authority.',
                409,
            );
        }

        if (strtolower(trim($trustedRevision)) === 'draft') {
            throw new PickupDomainException(
                'unconfirmed_snapshot',
                "Historical archive cannot confirm a draft revision '{$trustedRevision}'.",
                409,
            );
        }

        if (! hash_equals($trustedSiteId, $scope->siteId)) {
            throw new PickupDomainException(
                'historical_site_mismatch',
                "SiteScope '{$scope->siteId}' does not match trusted historical siteId '{$trustedSiteId}'.",
                403,
            );
        }

        if (array_key_exists('siteId', $data)
            && (! is_string($data['siteId']) || ! hash_equals($scope->siteId, $data['siteId']))) {
            throw new PickupDomainException(
                'historical_site_mismatch',
                'Historical snapshot payload siteId does not match SiteScope.',
                403,
            );
        }

        if (array_key_exists('installationId', $data)
            && (! is_string($data['installationId']) || ! hash_equals($scope->installationId, $data['installationId']))) {
            throw new PickupDomainException(
                'historical_site_mismatch',
                'Historical snapshot payload installationId does not match SiteScope.',
                403,
            );
        }

        if (array_key_exists('confirmed', $data) && $data['confirmed'] !== true) {
            throw new PickupDomainException(
                'unconfirmed_snapshot',
                'Historical snapshot explicitly marked unconfirmed cannot be loaded.',
                409,
            );
        }

        if (array_key_exists('confirmedBy', $data)
            && (! is_string($data['confirmedBy']) || trim($data['confirmedBy']) === '' || ! hash_equals($authority, $data['confirmedBy']))) {
            throw new PickupDomainException(
                'historical_authority_mismatch',
                'Historical snapshot confirmedBy does not match trusted authority.',
                409,
            );
        }

        $payloadRevision = is_string($data['revision'] ?? null) ? trim($data['revision']) : '';
        if ($payloadRevision === '' || strtolower($payloadRevision) === 'draft') {
            throw new PickupDomainException(
                'unconfirmed_snapshot',
                "Historical snapshot payload has missing or draft revision '{$payloadRevision}'.",
                409,
            );
        }
        if (! hash_equals($trustedRevision, $payloadRevision)) {
            throw new PickupDomainException(
                'historical_revision_mismatch',
                "Historical snapshot revision '{$payloadRevision}' does not match trusted revision '{$trustedRevision}'.",
                409,
            );
        }

        $payloadGeneration = is_string($data['generation'] ?? null) ? trim($data['generation']) : '';
        if ($payloadGeneration === '' || ! hash_equals($trustedGeneration, $payloadGeneration)) {
            throw new PickupDomainException(
                'historical_generation_mismatch',
                "Historical snapshot generation '{$payloadGeneration}' does not match trusted generation '{$trustedGeneration}'.",
                409,
            );
        }

        if (! is_array($data['collection'] ?? null) || ! is_array($data['items'] ?? null)) {
            throw new PickupDomainException(
                'invalid_historical_snapshot',
                'Historical snapshot payload must contain collection and items arrays.',
                409,
            );
        }

        $colLocale = $data['collection']['locale'] ?? null;
        if ($colLocale !== null && (! is_string($colLocale) || ! hash_equals($scope->locale, $colLocale))) {
            throw new PickupDomainException(
                'historical_site_mismatch',
                'Historical snapshot collection locale does not match SiteScope locale.',
                403,
            );
        }

        return self::buildFromPayload(
            scope: $scope,
            data: $data,
            revision: $payloadRevision,
            generation: $payloadGeneration,
            confirmedBy: $authority,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function buildFromPayload(
        SiteScope $scope,
        array $data,
        string $revision,
        string $generation,
        string $confirmedBy,
    ): self {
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
            revision: $revision,
            generation: $generation,
            confirmedBy: $confirmedBy,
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
