<?php

declare(strict_types=1);

namespace Studio\Pickup\Queries;

use FlexCMS\Sites\SiteScope;
use JsonException;
use Studio\Pickup\Exceptions\PickupDomainException;

/**
 * Trusted loader for unmodified historical published snapshots (such as legacy v1 r7/g41)
 * created before inline `confirmed`/`confirmedBy` metadata fields were added.
 *
 * Publication trust is anchored strictly in the loader's trusted historical context
 * (`siteId`, `revision`, `generation`, `authority`, and optional pinned raw-file SHA-256),
 * never in caller-supplied editorial drafts.
 */
final readonly class HistoricalSnapshotLoader
{
    public function __construct(
        public string $trustedSiteId,
        public string $trustedRevision,
        public string $trustedGeneration,
        public string $authority,
        public ?string $expectedSha256 = null,
    ) {
        if (trim($this->trustedSiteId) === ''
            || trim($this->trustedRevision) === ''
            || trim($this->trustedGeneration) === ''
            || trim($this->authority) === '') {
            throw new PickupDomainException(
                'invalid_historical_context',
                'HistoricalSnapshotLoader requires non-empty siteId, revision, generation, and authority.',
                409,
            );
        }

        if (strtolower(trim($this->trustedRevision)) === 'draft') {
            throw new PickupDomainException(
                'unconfirmed_snapshot',
                "HistoricalSnapshotLoader refuses draft revision '{$this->trustedRevision}'.",
                409,
            );
        }

        if ($this->expectedSha256 !== null) {
            $normalized = strtolower(trim($this->expectedSha256));
            if (strlen($normalized) !== 64 || ! ctype_xdigit($normalized)) {
                throw new PickupDomainException(
                    'invalid_historical_context',
                    'HistoricalSnapshotLoader expectedSha256 must be a 64-char hex SHA-256 digest when provided.',
                    409,
                );
            }
        }
    }

    /**
     * Loads and validates an unmodified historical snapshot JSON file from disk.
     */
    public function loadFile(SiteScope $scope, string $path): ConfirmedSnapshot
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new PickupDomainException(
                'historical_snapshot_missing',
                "Historical snapshot file '{$path}' is missing or unreadable.",
                404,
            );
        }

        $raw = file_get_contents($path);
        if (! is_string($raw)) {
            throw new PickupDomainException(
                'historical_snapshot_missing',
                "Failed reading historical snapshot file '{$path}'.",
                404,
            );
        }

        if ($this->expectedSha256 !== null) {
            $expected = strtolower(trim($this->expectedSha256));
            $actual = hash('sha256', $raw);
            if (! hash_equals($expected, $actual)) {
                throw new PickupDomainException(
                    'historical_digest_mismatch',
                    'Historical snapshot file SHA-256 does not match pinned archive digest.',
                    409,
                    ['expected' => $expected, 'actual' => $actual],
                );
            }
        }

        try {
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new PickupDomainException(
                'invalid_historical_snapshot',
                'Historical snapshot file contains invalid JSON.',
                409,
                previous: $e,
            );
        }

        if (! is_array($decoded)) {
            throw new PickupDomainException(
                'invalid_historical_snapshot',
                'Historical snapshot JSON root must be an object.',
                409,
            );
        }

        return $this->loadArray($scope, $decoded);
    }

    /**
     * Loads and validates an unmodified historical snapshot payload array under this loader's trusted context.
     *
     * @param  array<string, mixed>  $data
     */
    public function loadArray(SiteScope $scope, array $data): ConfirmedSnapshot
    {
        return ConfirmedSnapshot::fromHistoricalArchive(
            scope: $scope,
            data: $data,
            trustedSiteId: $this->trustedSiteId,
            trustedRevision: $this->trustedRevision,
            trustedGeneration: $this->trustedGeneration,
            authority: $this->authority,
        );
    }
}
