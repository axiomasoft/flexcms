<?php

declare(strict_types=1);

namespace FlexCMS\Content\Blueprints\Snapshots;

use FlexCMS\Content\Blueprints\Exceptions\SchemaCompileException;
use JsonException;

/**
 * Trusted loader for unmodified historical published Blueprint snapshots.
 */
final readonly class HistoricalSnapshotLoader
{
    public function __construct(
        public string $installationId,
        public string $trustedSiteId,
        public string $trustedLocale,
        public string $trustedRevision,
        public string $trustedReleaseRef,
        public string $authority,
        public ?string $expectedSha256 = null,
    ) {
        if (trim($this->installationId) === ''
            || trim($this->trustedSiteId) === ''
            || trim($this->trustedLocale) === ''
            || trim($this->trustedRevision) === ''
            || trim($this->trustedReleaseRef) === ''
            || trim($this->authority) === '') {
            throw new SchemaCompileException(
                'invalid_historical_context',
                'HistoricalSnapshotLoader requires non-empty installationId, siteId, locale, revision, releaseRef, and authority.',
            );
        }

        if (strtolower(trim($this->trustedRevision)) === 'draft') {
            throw new SchemaCompileException(
                'unconfirmed_snapshot',
                "HistoricalSnapshotLoader refuses draft revision '{$this->trustedRevision}'.",
            );
        }

        if ($this->expectedSha256 !== null) {
            $normalized = strtolower(trim($this->expectedSha256));
            if (strlen($normalized) !== 64 || ! ctype_xdigit($normalized)) {
                throw new SchemaCompileException(
                    'invalid_historical_context',
                    'HistoricalSnapshotLoader expectedSha256 must be a 64-char hex SHA-256 digest when provided.',
                );
            }
        }
    }

    public function loadFile(string $path): ConfirmedSnapshot
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new SchemaCompileException('historical_snapshot_missing', "Historical snapshot file '{$path}' is missing or unreadable.");
        }

        $raw = file_get_contents($path);
        if (! is_string($raw)) {
            throw new SchemaCompileException('historical_snapshot_missing', "Failed reading historical snapshot file '{$path}'.");
        }

        if ($this->expectedSha256 !== null) {
            $expected = strtolower(trim($this->expectedSha256));
            $actual = hash('sha256', $raw);
            if (! hash_equals($expected, $actual)) {
                throw new SchemaCompileException(
                    'historical_digest_mismatch',
                    'Historical snapshot file SHA-256 does not match pinned archive digest.',
                    ['expected' => $expected, 'actual' => $actual],
                );
            }
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new SchemaCompileException('invalid_historical_snapshot', 'Historical snapshot file contains invalid JSON.', [], $e);
        }

        if (! is_array($decoded)) {
            throw new SchemaCompileException('invalid_historical_snapshot', 'Historical snapshot JSON root must be an object.');
        }

        return $this->loadArray($decoded);
    }

    /** @param array<string, mixed> $data */
    public function loadArray(array $data): ConfirmedSnapshot
    {
        if (array_key_exists('confirmed', $data) && $data['confirmed'] !== true) {
            throw new SchemaCompileException('unconfirmed_snapshot', 'Historical snapshot explicitly marked unconfirmed cannot be loaded.');
        }

        if (isset($data['siteId']) && (! is_string($data['siteId']) || ! hash_equals($this->trustedSiteId, $data['siteId']))) {
            throw new SchemaCompileException('historical_site_mismatch', 'Historical snapshot siteId mismatch.');
        }

        $col = is_array($data['collection'] ?? null) ? $data['collection'] : [];
        $filters = is_array($col['filters'] ?? null) ? $col['filters'] : [];
        $cleanFilters = [];
        foreach ($filters as $k => $v) {
            if (is_string($k) && (is_scalar($v) || $v === null)) {
                $cleanFilters[$k] = $v;
            }
        }

        $key = new CollectionKey(
            collection: is_string($col['collection'] ?? null) ? $col['collection'] : 'default',
            filters: $cleanFilters,
            limit: is_int($col['limit'] ?? null) ? $col['limit'] : 12,
            afterId: isset($col['afterId']) && is_string($col['afterId']) ? $col['afterId'] : null,
            schemaVersion: is_int($data['schemaVersion'] ?? null) ? $data['schemaVersion'] : 1,
        );

        /** @var array<string, mixed> $context */
        $context = is_array($data['context'] ?? null) ? $data['context'] : [];
        /** @var list<array<string, mixed>> $items */
        $items = is_array($data['items'] ?? null) ? array_values($data['items']) : [];

        $digest = RecordSnapshot::computeDigest(
            $this->installationId,
            $this->trustedSiteId,
            $this->trustedLocale,
            $key,
            $context,
            $items,
        );

        return new ConfirmedSnapshot(
            revision: $this->trustedRevision,
            releaseRef: $this->trustedReleaseRef,
            confirmedBy: $this->authority,
            installationId: $this->installationId,
            siteId: $this->trustedSiteId,
            locale: $this->trustedLocale,
            schemaVersion: $key->schemaVersion,
            collectionKey: $key,
            context: $context,
            items: $items,
            sourceDigest: $digest,
        );
    }
}
