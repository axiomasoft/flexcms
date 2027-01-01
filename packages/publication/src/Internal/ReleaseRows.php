<?php

declare(strict_types=1);

namespace Flex\Publication\Internal;

use DateTimeImmutable;
use Flex\Content\Documents\StrictJsonDecoder;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\PublicationGuard;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\ExpectedHead;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\PublishedGrantKey;
use Flex\Publication\Data\ReleaseRef;
use Flex\Publication\Data\RouteMap;
use Flex\Publication\Exceptions\PublicationException;
use Illuminate\Database\ConnectionInterface;

/**
 * Low-level PostgreSQL repository owned exclusively by CMS Publication
 * (`pub_releases`, `pub_release_heads`, `pub_routes`, `pub_preview_tokens`).
 * Every query is strictly scoped by (installation_id, site_id).
 */
class ReleaseRows implements ReleaseRepository
{
    /** @param iterable<PublicationGuard> $guards */
    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly StrictJsonDecoder $jsonDecoder = new StrictJsonDecoder,
        private readonly iterable $guards = [],
        private readonly ?ManifestMemo $manifestMemo = null,
    ) {}

    public function db(): ConnectionInterface
    {
        return $this->connection;
    }

    public function ensureHead(ExecutionContext $scope): void
    {
        $this->db()->statement(
            'INSERT INTO pub_release_heads (installation_id, site_id, release_no, updated_at)
             VALUES (?, ?, NULL, clock_timestamp())
             ON CONFLICT (installation_id, site_id) DO NOTHING',
            [$scope->installationId, $scope->scope->scopeId],
        );
    }

    public function head(ExecutionContext $scope): ReleaseRef
    {
        $siteId = $scope->scope->scopeId;
        // Read both pins from the same statement snapshot. A hit never transfers the full JSON manifest.
        $row = $this->db()->selectOne(
            'SELECT h.release_no, r.manifest_hash FROM pub_release_heads h
              LEFT JOIN pub_releases r USING (installation_id, site_id, release_no)
             WHERE h.installation_id = ? AND h.site_id = ?',
            [$scope->installationId, $siteId],
        );

        if ($row === null) {
            return new ReleaseRef($scope->installationId, $siteId, null);
        }

        return new ReleaseRef(
            $scope->installationId,
            $siteId,
            self::nullableInt($row->release_no),
            is_string($row->manifest_hash) ? $row->manifest_hash : null,
        );
    }

    public function lockHead(ExecutionContext $scope): ReleaseRef
    {
        $siteId = $scope->scope->scopeId;
        $this->ensureHead($scope);
        $row = $this->db()->table('pub_release_heads')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $siteId)
            ->lockForUpdate()
            ->first(['release_no']);

        if ($row === null) {
            throw new PublicationException('head_unavailable', 503, 'Unable to lock pub_release_heads row for site.');
        }

        return new ReleaseRef(
            $scope->installationId,
            $siteId,
            self::nullableInt($row->release_no),
        );
    }

    public function sharedLockHead(ExecutionContext $scope): void
    {
        $this->db()->table('pub_release_heads')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
            ->sharedLock()
            ->first(['release_no']);
    }

    public function load(ExecutionContext $scope, ReleaseRef $ref): ?Manifest
    {
        $siteId = $scope->scope->scopeId;
        if ($ref->installationId !== $scope->installationId || $ref->siteId !== $siteId) {
            throw new PublicationException('hidden', 404, 'ReleaseRef scope mismatch.');
        }
        if ($ref->releaseNo === null) {
            return null;
        }

        $epochKey = $scope->restoreEpoch.':'.$scope->tenantId;
        if ($this->manifestMemo instanceof ManifestMemo) {
            $cached = $this->manifestMemo->get($scope->installationId, $siteId, $epochKey, $ref->releaseNo);
            if ($cached instanceof Manifest) {
                return $cached;
            }
        }

        $row = $this->db()->table('pub_releases')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $siteId)
            ->where('release_no', $ref->releaseNo)
            ->first(['manifest', 'manifest_hash']);

        if ($row === null) {
            throw new PublicationException('release_not_found', 404, "Release {$ref->releaseNo} not found.");
        }

        $decoded = $this->jsonDecoder->decodeObject(self::str($row->manifest));
        $manifest = Manifest::fromArray($decoded);
        if (! hash_equals(self::str($row->manifest_hash), $manifest->manifestHash)) {
            throw new PublicationException('corrupt_manifest', 500, 'Stored manifest_hash mismatch.');
        }

        $this->manifestMemo?->put($scope->installationId, $siteId, $epochKey, $ref->releaseNo, $manifest);

        return $manifest;
    }

    /** @return ?array<string, mixed> */
    public function findReceiptByOperationKey(ExecutionContext $scope, string $operationKey): ?array
    {
        $row = $this->db()->table('pub_releases')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
            ->where('operation_key', $operationKey)
            ->first([
                'release_no',
                'base_release_no',
                'operation_key',
                'input_hash',
                'subject_id',
                'impact_hash',
                'manifest',
                'manifest_hash',
                'event_id',
                'created_at',
            ]);

        if ($row === null) {
            return null;
        }

        return [
            'release_no' => self::int($row->release_no),
            'base_release_no' => self::nullableInt($row->base_release_no),
            'operation_key' => self::str($row->operation_key),
            'input_hash' => self::str($row->input_hash),
            'subject_id' => self::str($row->subject_id),
            'impact_hash' => self::str($row->impact_hash),
            'manifest' => $this->jsonDecoder->decodeObject(self::str($row->manifest)),
            'manifest_hash' => self::str($row->manifest_hash),
            'event_id' => self::str($row->event_id),
            'created_at' => self::str($row->created_at),
        ];
    }

    public function insertRelease(
        ExecutionContext $scope,
        Manifest $manifest,
        string $operationKey,
        string $inputHash,
        string $subjectId,
        string $impactHash,
        string $eventId,
        DateTimeImmutable $createdAt,
    ): void {
        $this->db()->statement(
            'INSERT INTO pub_releases
                (installation_id, site_id, release_no, base_release_no, operation_key, input_hash, subject_id, impact_hash, manifest, manifest_hash, event_id, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb), ?, ?, ?)',
            [
                $scope->installationId,
                $scope->scope->scopeId,
                $manifest->releaseNo,
                $manifest->baseReleaseNo,
                $operationKey,
                $inputHash,
                $subjectId,
                $impactHash,
                $manifest->canonicalJson(),
                $manifest->manifestHash,
                $eventId,
                $createdAt->format('Y-m-d H:i:s.uP'),
            ],
        );
    }

    public function insertRoutes(ExecutionContext $scope, int $releaseNo, RouteMap $routeMap): void
    {
        foreach ($routeMap->entries as $entry) {
            $this->db()->statement(
                'INSERT INTO pub_routes
                    (installation_id, site_id, locale, release_no, normalized_path, owner, target, kind, indexable)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $scope->installationId,
                    $scope->scope->scopeId,
                    $entry->locale,
                    $releaseNo,
                    $entry->normalizedPath,
                    $entry->owner,
                    $entry->target,
                    $entry->kind,
                    $entry->indexable ? 'true' : 'false',
                ],
            );
        }
    }

    /**
     * Exact conditional CAS advance of pub_release_heads per DDL-04.
     */
    public function advance(ExecutionContext $scope, ExpectedHead $expected, Manifest $manifest): bool
    {
        foreach ($this->guards as $guard) {
            $guard->assertCanAdvance($scope, $expected, $manifest);
        }

        $rows = $this->db()->select(
            'UPDATE pub_release_heads
                SET release_no = ?, updated_at = clock_timestamp()
              WHERE installation_id = ? AND site_id = ?
                AND release_no IS NOT DISTINCT FROM CAST(? AS bigint)
              RETURNING release_no',
            [
                $manifest->releaseNo,
                $scope->installationId,
                $scope->scope->scopeId,
                $expected->releaseNo,
            ],
        );

        return count($rows) === 1
            && is_object($rows[0])
            && property_exists($rows[0], 'release_no')
            && self::int($rows[0]->release_no) === $manifest->releaseNo;
    }

    /**
     * Resolves a normalized path directly to its canonical target in one SQL query.
     *
     * @return ?array{release_no: int, locale: string, kind: string, owner: string, target: string, canonical_path: ?string}
     */
    public function resolveRoute(
        ExecutionContext $scope,
        string $locale,
        string $normalizedPath,
        ?int $pinnedReleaseNo = null,
    ): ?array {
        $siteId = $scope->scope->scopeId;
        if ($pinnedReleaseNo !== null) {
            $row = $this->db()->selectOne(
                "SELECT r.release_no, r.locale, r.kind, r.owner, r.target, c.normalized_path AS canonical_path
                   FROM pub_routes r
                   LEFT JOIN pub_routes c
                     ON (c.installation_id, c.site_id, c.locale, c.release_no, c.owner, c.target) =
                        (r.installation_id, r.site_id, r.locale, r.release_no, r.owner, r.target)
                    AND c.kind = 'canonical'
                  WHERE r.installation_id = ? AND r.site_id = ? AND r.release_no = ? AND r.locale = ?
                    AND r.normalized_path = ?",
                [$scope->installationId, $siteId, $pinnedReleaseNo, $locale, $normalizedPath],
            );
        } else {
            $row = $this->db()->selectOne(
                "SELECT h.release_no, r.locale, r.kind, r.owner, r.target, c.normalized_path AS canonical_path
                   FROM pub_release_heads h
                   JOIN pub_routes r USING (installation_id, site_id, release_no)
                   LEFT JOIN pub_routes c
                     ON (c.installation_id, c.site_id, c.locale, c.release_no, c.owner, c.target) =
                        (r.installation_id, r.site_id, r.locale, r.release_no, r.owner, r.target)
                    AND c.kind = 'canonical'
                  WHERE h.installation_id = ? AND h.site_id = ? AND r.locale = ?
                    AND r.normalized_path = ?",
                [$scope->installationId, $siteId, $locale, $normalizedPath],
            );
        }

        if ($row === null) {
            return null;
        }

        return [
            'release_no' => self::int($row->release_no),
            'locale' => self::str($row->locale),
            'kind' => self::str($row->kind),
            'owner' => self::str($row->owner),
            'target' => self::str($row->target),
            'canonical_path' => $row->canonical_path !== null ? self::str($row->canonical_path) : null,
        ];
    }

    public function containsPlacementInActiveHead(ExecutionContext $scope, PublishedGrantKey $key): bool
    {
        $row = $this->db()->selectOne(
            "SELECT h.release_no, g.manifest->'placements' AS placements_json
               FROM pub_release_heads h
               LEFT JOIN pub_releases g
                 ON g.installation_id = h.installation_id
                AND g.site_id = h.site_id
                AND g.release_no = h.release_no
              WHERE h.installation_id = ? AND h.site_id = ?",
            [$scope->installationId, $scope->scope->scopeId],
        );

        if ($row === null || $row->release_no === null || $row->placements_json === null) {
            return false;
        }

        $placements = json_decode(self::str($row->placements_json), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($placements)) {
            return false;
        }

        foreach ($placements as $entry) {
            if (is_string($entry) && $entry === $key->grantId) {
                return true;
            }
            if (! is_array($entry)) {
                continue;
            }
            if (($entry['grantId'] ?? $entry['placementId'] ?? null) !== $key->grantId) {
                continue;
            }
            if (isset($entry['version']) && (int) $entry['version'] !== $key->version) {
                continue;
            }
            if ($key->profile !== null && ($entry['profile'] ?? null) !== $key->profile) {
                continue;
            }

            return true;
        }

        return false;
    }

    public function isPlacementRetained(ExecutionContext $scope, string $grantId, int $version): bool
    {
        $rows = $this->db()->select(
            "SELECT manifest->'placements' AS placements_json
               FROM pub_releases
              WHERE installation_id = ? AND site_id = ?
              ORDER BY release_no DESC",
            [$scope->installationId, $scope->scope->scopeId],
        );

        foreach ($rows as $row) {
            if (! is_object($row) || ! property_exists($row, 'placements_json')) {
                continue;
            }
            $placements = json_decode(self::str($row->placements_json), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($placements)) {
                continue;
            }
            foreach ($placements as $entry) {
                if (is_string($entry) && $entry === $grantId) {
                    return true;
                }
                if (
                    is_array($entry)
                    && ($entry['grantId'] ?? $entry['placementId'] ?? null) === $grantId
                    && (! isset($entry['version']) || (int) $entry['version'] === $version)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<array<string, mixed>> */
    public function listReleases(ExecutionContext $scope): array
    {
        return array_values($this->db()->table('pub_releases')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
            ->orderBy('release_no')
            ->get(['release_no', 'base_release_no', 'operation_key', 'subject_id', 'impact_hash', 'manifest_hash', 'event_id', 'created_at'])
            ->map(static fn (object $r): array => [
                'release_no' => self::int($r->release_no),
                'base_release_no' => self::nullableInt($r->base_release_no),
                'operation_key' => self::str($r->operation_key),
                'subject_id' => self::str($r->subject_id),
                'impact_hash' => self::str($r->impact_hash),
                'manifest_hash' => self::str($r->manifest_hash),
                'event_id' => self::str($r->event_id),
                'created_at' => self::str($r->created_at),
            ])
            ->all());
    }

    /** @return list<array<string, mixed>> */
    public function listRoutesForRelease(ExecutionContext $scope, int $releaseNo): array
    {
        return array_values($this->db()->table('pub_routes')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
            ->where('release_no', $releaseNo)
            ->orderBy('locale')
            ->orderBy('normalized_path')
            ->get()
            ->map(static fn (object $r): array => [
                'locale' => self::str($r->locale),
                'release_no' => self::int($r->release_no),
                'normalized_path' => self::str($r->normalized_path),
                'owner' => self::str($r->owner),
                'target' => self::str($r->target),
                'kind' => self::str($r->kind),
                'indexable' => (bool) $r->indexable,
            ])
            ->all());
    }

    public function issuePreviewToken(
        ExecutionContext $scope,
        string $documentId,
        string $locale,
        int $draftVersion,
        string $issuedBy,
        DateTimeImmutable $expiresAt,
        ?string $tokenHash = null,
    ): string {
        $hash = $tokenHash ?? hash('sha256', random_bytes(32));
        if (preg_match('/\A[0-9a-f]{64}\z/D', $hash) !== 1) {
            throw new PublicationException('invalid_preview_token', 422, 'token_hash must be 64 lowercase hex characters.');
        }

        $this->db()->table('pub_preview_tokens')->insert([
            'token_hash' => $hash,
            'installation_id' => $scope->installationId,
            'site_id' => $scope->scope->scopeId,
            'document_id' => $documentId,
            'locale' => $locale,
            'draft_version' => $draftVersion,
            'issued_by' => $issuedBy,
            'expires_at' => $expiresAt->format('Y-m-d H:i:s.uP'),
            'consumed_at' => null,
        ]);

        return $hash;
    }

    /** @return ?array{installation_id: string, site_id: string, document_id: string, locale: string, draft_version: int, issued_by: string, expires_at: string} */
    public function consumePreviewToken(ExecutionContext $scope, string $tokenHash, ?DateTimeImmutable $now = null): ?array
    {
        $ts = ($now ?? new DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP');
        $rows = $this->db()->select(
            'UPDATE pub_preview_tokens
                SET consumed_at = ?
              WHERE token_hash = ?
                AND installation_id = ?
                AND site_id = ?
                AND consumed_at IS NULL
                AND expires_at > ?
              RETURNING installation_id, site_id, document_id, locale, draft_version, issued_by, expires_at',
            [$ts, $tokenHash, $scope->installationId, $scope->scope->scopeId, $ts],
        );

        if (count($rows) !== 1 || ! is_object($rows[0])) {
            return null;
        }

        $row = $rows[0];
        $vars = get_object_vars($row);

        return [
            'installation_id' => self::str($vars['installation_id'] ?? null),
            'site_id' => self::str($vars['site_id'] ?? null),
            'document_id' => self::str($vars['document_id'] ?? null),
            'locale' => self::str($vars['locale'] ?? null),
            'draft_version' => self::int($vars['draft_version'] ?? null),
            'issued_by' => self::str($vars['issued_by'] ?? null),
            'expires_at' => self::str($vars['expires_at'] ?? null),
        ];
    }

    private static function str(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
    }

    private static function int(mixed $value): int
    {
        return is_int($value) || is_string($value) ? (int) $value : 0;
    }

    private static function nullableInt(mixed $value): ?int
    {
        return $value === null ? null : self::int($value);
    }
}
