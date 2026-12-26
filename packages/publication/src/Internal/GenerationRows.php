<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Internal;

use DateTimeImmutable;
use FlexCMS\Content\Documents\StrictJsonDecoder;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Contracts\PublicationGuard;
use FlexCMS\Publication\Data\ExpectedHead;
use FlexCMS\Publication\Data\GenerationRef;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\PublishedGrantKey;
use FlexCMS\Publication\Data\RouteMap;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Sites\SiteScope;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Low-level PostgreSQL repository owned exclusively by CMS Publication (`pub_generations`, `pub_heads`, `pub_routes`).
 * Every query is strictly scoped by (installation_id, site_id) from a verified SiteScope.
 */
class GenerationRows implements GenerationRepository
{
    /** @param iterable<PublicationGuard> $guards */
    public function __construct(
        private readonly ?ConnectionInterface $connection = null,
        private readonly StrictJsonDecoder $jsonDecoder = new StrictJsonDecoder,
        private readonly iterable $guards = [],
    ) {}

    public function db(): ConnectionInterface
    {
        return $this->connection ?? DB::connection();
    }

    /**
     * Ensures the site has a pre-created pub_heads row with NULL active generation (04-publication.md).
     */
    public function ensureHead(SiteScope $scope): void
    {
        $this->db()->statement(
            'INSERT INTO pub_heads (installation_id, site_id, generation)
             VALUES (?, ?, NULL)
             ON CONFLICT (installation_id, site_id) DO NOTHING',
            [$scope->installationId, $scope->siteId],
        );
    }

    public function head(SiteScope $scope): GenerationRef
    {
        $row = $this->db()->table('pub_heads')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->first(['generation']);

        if ($row === null) {
            return new GenerationRef($scope->installationId, $scope->siteId, null);
        }

        return new GenerationRef(
            $scope->installationId,
            $scope->siteId,
            self::nullableInt($row->generation),
        );
    }

    /**
     * Acquires row-level FOR UPDATE lock on pub_heads for (installation_id, site_id) inside a transaction.
     */
    public function lockHead(SiteScope $scope): GenerationRef
    {
        $this->ensureHead($scope);
        $row = $this->db()->table('pub_heads')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->lockForUpdate()
            ->first(['generation']);

        if ($row === null) {
            throw new PublicationException('head_unavailable', 503, 'Unable to lock pub_heads row for site.');
        }

        return new GenerationRef(
            $scope->installationId,
            $scope->siteId,
            self::nullableInt($row->generation),
        );
    }

    public function sharedLockHead(SiteScope $scope): void
    {
        $this->db()->table('pub_heads')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->sharedLock()
            ->first(['generation']);
    }

    public function load(SiteScope $scope, GenerationRef $ref): ?Manifest
    {
        if ($ref->installationId !== $scope->installationId || $ref->siteId !== $scope->siteId) {
            throw new PublicationException('hidden', 404, 'GenerationRef scope mismatch.');
        }
        if ($ref->generation === null) {
            return null;
        }

        $row = $this->db()->table('pub_generations')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->where('generation', $ref->generation)
            ->first(['manifest', 'manifest_hash']);

        if ($row === null) {
            throw new PublicationException('generation_not_found', 404, "Generation {$ref->generation} not found.");
        }

        $decoded = $this->jsonDecoder->decodeObject(self::str($row->manifest));
        $manifest = Manifest::fromArray($decoded);
        if (! hash_equals(self::str($row->manifest_hash), $manifest->manifestHash)) {
            throw new PublicationException('corrupt_manifest', 500, 'Stored manifest_hash mismatch.');
        }

        return $manifest;
    }

    /** @return ?array<string, mixed> */
    public function findReceiptByOperationKey(SiteScope $scope, string $operationKey): ?array
    {
        $row = $this->db()->table('pub_generations')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->where('operation_key', $operationKey)
            ->first([
                'generation',
                'base_generation',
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
            'generation' => self::int($row->generation),
            'base_generation' => self::nullableInt($row->base_generation),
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

    public function insertGeneration(
        SiteScope $scope,
        Manifest $manifest,
        string $operationKey,
        string $inputHash,
        string $subjectId,
        string $impactHash,
        string $eventId,
        DateTimeImmutable $createdAt,
    ): void {
        $this->db()->statement(
            'INSERT INTO pub_generations
                (installation_id, site_id, generation, base_generation, operation_key, input_hash, subject_id, impact_hash, manifest, manifest_hash, event_id, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb), ?, ?, ?)',
            [
                $scope->installationId,
                $scope->siteId,
                $manifest->generation,
                $manifest->baseGeneration,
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

    public function insertRoutes(SiteScope $scope, int $generation, RouteMap $routeMap): void
    {
        foreach ($routeMap->entries as $entry) {
            $this->db()->statement(
                'INSERT INTO pub_routes
                    (installation_id, site_id, locale, generation, normalized_path, owner, target, kind, indexable)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $scope->installationId,
                    $scope->siteId,
                    $entry->locale,
                    $generation,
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
     * Exact conditional CAS advance of pub_heads from 03-content-publication.md.
     */
    public function advance(SiteScope $scope, ExpectedHead $expected, Manifest $manifest): bool
    {
        foreach ($this->guards as $guard) {
            $guard->assertCanAdvance($scope, $expected, $manifest);
        }

        $rows = $this->db()->select(
            'UPDATE pub_heads SET generation = ?
              WHERE installation_id = ? AND site_id = ?
                AND generation IS NOT DISTINCT FROM CAST(? AS bigint)
              RETURNING generation',
            [
                $manifest->generation,
                $scope->installationId,
                $scope->siteId,
                $expected->generation,
            ],
        );

        return count($rows) === 1 && is_object($rows[0]) && property_exists($rows[0], 'generation') && self::int($rows[0]->generation) === $manifest->generation;
    }

    /**
     * Resolves a normalized path directly to its canonical target in one SQL query (03-content-publication.md).
     * When $pinnedGeneration is provided, reads strictly from that generation (for CrossingRead isolation).
     *
     * @return ?array{generation: int, locale: string, kind: string, owner: string, target: string, canonical_path: ?string}
     */
    public function resolveRoute(
        SiteScope $scope,
        string $locale,
        string $normalizedPath,
        ?int $pinnedGeneration = null,
    ): ?array {
        if ($pinnedGeneration !== null) {
            $row = $this->db()->selectOne(
                "SELECT r.generation, r.locale, r.kind, r.owner, r.target, c.normalized_path AS canonical_path
                   FROM pub_routes r
                   LEFT JOIN pub_routes c
                     ON (c.installation_id, c.site_id, c.locale, c.generation, c.owner, c.target) =
                        (r.installation_id, r.site_id, r.locale, r.generation, r.owner, r.target)
                    AND c.kind = 'canonical'
                  WHERE r.installation_id = ? AND r.site_id = ? AND r.generation = ? AND r.locale = ?
                    AND r.normalized_path = ?",
                [$scope->installationId, $scope->siteId, $pinnedGeneration, $locale, $normalizedPath],
            );
        } else {
            $row = $this->db()->selectOne(
                "SELECT h.generation, r.locale, r.kind, r.owner, r.target, c.normalized_path AS canonical_path
                   FROM pub_heads h
                   JOIN pub_routes r USING (installation_id, site_id, generation)
                   LEFT JOIN pub_routes c
                     ON (c.installation_id, c.site_id, c.locale, c.generation, c.owner, c.target) =
                        (r.installation_id, r.site_id, r.locale, r.generation, r.owner, r.target)
                    AND c.kind = 'canonical'
                  WHERE h.installation_id = ? AND h.site_id = ? AND r.locale = ?
                    AND r.normalized_path = ?",
                [$scope->installationId, $scope->siteId, $locale, $normalizedPath],
            );
        }

        if ($row === null) {
            return null;
        }

        return [
            'generation' => self::int($row->generation),
            'locale' => self::str($row->locale),
            'kind' => self::str($row->kind),
            'owner' => self::str($row->owner),
            'target' => self::str($row->target),
            'canonical_path' => $row->canonical_path !== null ? self::str($row->canonical_path) : null,
        ];
    }

    /**
     * Checks if a grant (grantId, version, optional profile) is active in the current published head manifest
     * WITHOUT rendering any page. Throws 503 if active head cannot be confirmed.
     */
    public function containsGrantInActiveHead(SiteScope $scope, PublishedGrantKey $key): bool
    {
        $row = $this->db()->selectOne(
            "SELECT h.generation, g.manifest->'grants' AS grants_json
               FROM pub_heads h
               LEFT JOIN pub_generations g
                 ON g.installation_id = h.installation_id
                AND g.site_id = h.site_id
                AND g.generation = h.generation
              WHERE h.installation_id = ? AND h.site_id = ?",
            [$scope->installationId, $scope->siteId],
        );

        if ($row === null || $row->generation === null || $row->grants_json === null) {
            return false;
        }

        $grants = json_decode(self::str($row->grants_json), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($grants)) {
            return false;
        }

        foreach ($grants as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            if (($entry['grantId'] ?? null) !== $key->grantId) {
                continue;
            }
            if ((int) ($entry['version'] ?? 0) !== $key->version) {
                continue;
            }
            if ($key->profile !== null && ($entry['profile'] ?? null) !== $key->profile) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * Checks if a grant is still referenced by ANY retained generation manifest for this site (T10 Retention::canRelease).
     */
    public function isGrantRetained(SiteScope $scope, string $grantId, int $version): bool
    {
        $rows = $this->db()->select(
            "SELECT manifest->'grants' AS grants_json
               FROM pub_generations
              WHERE installation_id = ? AND site_id = ?
              ORDER BY generation DESC",
            [$scope->installationId, $scope->siteId],
        );

        foreach ($rows as $row) {
            if (! is_object($row) || ! property_exists($row, 'grants_json')) {
                continue;
            }
            $grants = json_decode(self::str($row->grants_json), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($grants)) {
                continue;
            }
            foreach ($grants as $entry) {
                if (is_array($entry) && ($entry['grantId'] ?? null) === $grantId && (int) ($entry['version'] ?? 0) === $version) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<array<string, mixed>> */
    public function listGenerations(SiteScope $scope): array
    {
        return array_values($this->db()->table('pub_generations')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->orderBy('generation')
            ->get(['generation', 'base_generation', 'operation_key', 'subject_id', 'impact_hash', 'manifest_hash', 'event_id', 'created_at'])
            ->map(static fn (object $r): array => [
                'generation' => self::int($r->generation),
                'base_generation' => self::nullableInt($r->base_generation),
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
    public function listRoutesForGeneration(SiteScope $scope, int $generation): array
    {
        return array_values($this->db()->table('pub_routes')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->where('generation', $generation)
            ->orderBy('locale')
            ->orderBy('normalized_path')
            ->get()
            ->map(static fn (object $r): array => [
                'locale' => self::str($r->locale),
                'generation' => self::int($r->generation),
                'normalized_path' => self::str($r->normalized_path),
                'owner' => self::str($r->owner),
                'target' => self::str($r->target),
                'kind' => self::str($r->kind),
                'indexable' => (bool) $r->indexable,
            ])
            ->all());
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
