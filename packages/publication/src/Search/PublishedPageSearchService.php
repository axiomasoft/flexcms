<?php

declare(strict_types=1);

namespace Flex\Publication\Search;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\PageCache;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\PublishedSearchDocument;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Zero-external-server PostgreSQL 17 full-text search service over active published pages,
 * strictly enforcing `(installation_id, site_id, locale)` isolation and indexability.
 * Also supports pure in-memory ranking over {@see PublishedSearchDocument} collections.
 */
final readonly class PublishedPageSearchService
{
    public function __construct(
        private PublishedPageSearchProjector $projector,
        private ?ConnectionInterface $connection = null,
        private ?PageCache $cache = null,
        private ?ReleaseRepository $releases = null,
    ) {}

    public static function indexCacheKey(ExecutionContext $ctx, int $releaseNo, string $locale): string
    {
        return sprintf(
            'flex:search:idx:%s:%s:%s:r%d:%s',
            $ctx->installationId,
            $ctx->scope->scopeId,
            $ctx->restoreEpoch,
            $releaseNo,
            $locale,
        );
    }

    /**
     * Searches published indexable pages in the active release using PostgreSQL `websearch_to_tsquery`
     * when running on PostgreSQL, falling back cleanly to deterministic in-memory scoring otherwise.
     *
     * @return list<array{nodeId: string, locale: string, path: string, title: string, description: string, excerpt: string, rank: float}>
     */
    public function search(
        ExecutionContext $ctx,
        string $query,
        ?string $locale = null,
        int $limit = 20,
    ): array {
        $q = trim($query);
        if ($q === '') {
            return [];
        }
        $targetLocale = $locale !== null && $locale !== '' ? $locale : $ctx->locale;
        $boundedLimit = max(1, min(100, $limit));
        $docs = $this->loadDocuments($ctx, $targetLocale);

        if ($docs === []) {
            return [];
        }

        $conn = $this->connection ?? DB::connection();
        if ($conn instanceof Connection && $conn->getDriverName() === 'pgsql') {
            return $this->rankWithPostgresFts($conn, $docs, $q, $boundedLimit);
        }

        return $this->searchDocuments($docs, $q, $ctx->scope->scopeId, $targetLocale, $boundedLimit);
    }

    /**
     * Pure deterministic scorer over {@see PublishedSearchDocument} collections enforcing scope, locale, and public visibility.
     *
     * @param  list<PublishedSearchDocument>  $documents
     * @return list<array{nodeId: string, locale: string, path: string, title: string, description: string, excerpt: string, rank: float}>
     */
    public function searchDocuments(
        array $documents,
        string $query,
        string $siteId,
        string $locale,
        int $limit = 20,
    ): array {
        $q = mb_strtolower(trim($query));
        if ($q === '') {
            return [];
        }
        $split = preg_split('/\s+/u', $q);
        $tokens = array_values(array_filter(
            is_array($split) ? $split : [],
            static fn (string $t): bool => $t !== '',
        ));
        if ($tokens === []) {
            return [];
        }

        $hits = [];
        foreach ($documents as $doc) {
            if ($doc->scopeId !== $siteId || $doc->locale !== $locale || $doc->visibility !== 'public') {
                continue;
            }
            $title = is_string($doc->payload['title'] ?? null) ? $doc->payload['title'] : '';
            $description = is_string($doc->payload['description'] ?? null) ? $doc->payload['description'] : '';
            $body = is_string($doc->payload['body'] ?? null) ? $doc->payload['body'] : '';
            $path = is_string($doc->payload['path'] ?? null) ? $doc->payload['path'] : '/';
            $nodeId = is_string($doc->payload['nodeId'] ?? null) ? $doc->payload['nodeId'] : $doc->id;

            $titleLc = mb_strtolower($title);
            $descLc = mb_strtolower($description);
            $bodyLc = mb_strtolower($body);

            $score = 0.0;
            $matchedAll = true;
            foreach ($tokens as $tok) {
                $tMatches = substr_count($titleLc, $tok);
                $dMatches = substr_count($descLc, $tok);
                $bMatches = substr_count($bodyLc, $tok);
                if ($tMatches === 0 && $dMatches === 0 && $bMatches === 0) {
                    $matchedAll = false;
                    break;
                }
                $score += ($tMatches * 3.0) + ($dMatches * 2.0) + ($bMatches * 1.0);
            }

            if (! $matchedAll) {
                continue;
            }

            $excerptSource = $description !== '' ? $description : $body;
            $hits[] = [
                'nodeId' => $nodeId,
                'locale' => $doc->locale,
                'path' => $path,
                'title' => $title,
                'description' => $description,
                'excerpt' => mb_substr($excerptSource, 0, 200),
                'rank' => round($score, 4),
            ];
        }

        usort($hits, static function (array $a, array $b): int {
            $cmp = $b['rank'] <=> $a['rank'];

            return $cmp !== 0 ? $cmp : strcmp($a['path'], $b['path']);
        });

        return array_slice($hits, 0, max(1, min(100, $limit)));
    }

    /**
     * Ranks projected site/locale documents using native PostgreSQL 17 `setweight` + `websearch_to_tsquery` + `ts_rank_cd`.
     *
     * @param  list<PublishedSearchDocument>  $docs
     * @return list<array{nodeId: string, locale: string, path: string, title: string, description: string, excerpt: string, rank: float}>
     */
    private function rankWithPostgresFts(
        ConnectionInterface $conn,
        array $docs,
        string $query,
        int $limit,
    ): array {
        $items = [];
        foreach ($docs as $doc) {
            if ($doc->visibility !== 'public') {
                continue;
            }
            $items[] = [
                'nodeId' => is_string($doc->payload['nodeId'] ?? null) ? $doc->payload['nodeId'] : $doc->id,
                'locale' => $doc->locale,
                'path' => is_string($doc->payload['path'] ?? null) ? $doc->payload['path'] : '/',
                'title' => is_string($doc->payload['title'] ?? null) ? $doc->payload['title'] : '',
                'description' => is_string($doc->payload['description'] ?? null) ? $doc->payload['description'] : '',
                'body' => is_string($doc->payload['body'] ?? null) ? $doc->payload['body'] : '',
            ];
        }

        if ($items === []) {
            return [];
        }

        $json = json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $rows = $conn->select(
            <<<'SQL'
            WITH docs AS (
                SELECT
                    d->>'nodeId' AS node_id,
                    d->>'locale' AS locale,
                    d->>'path' AS path,
                    d->>'title' AS title,
                    d->>'description' AS description,
                    d->>'body' AS body,
                    (
                        setweight(to_tsvector('simple', COALESCE(d->>'title', '')), 'A')
                        || setweight(to_tsvector('simple', COALESCE(d->>'description', '')), 'B')
                        || setweight(to_tsvector('simple', COALESCE(d->>'body', '')), 'C')
                    ) AS tsv
                FROM jsonb_array_elements(?::jsonb) AS d
            ),
            q AS (
                SELECT websearch_to_tsquery('simple', ?) AS tsq
            )
            SELECT
                docs.node_id,
                docs.locale,
                docs.path,
                docs.title,
                docs.description,
                ts_headline(
                    'simple',
                    COALESCE(NULLIF(docs.description, ''), docs.body, docs.title),
                    q.tsq,
                    'MaxWords=28, MinWords=10, StartSel=<mark>, StopSel=</mark>'
                ) AS excerpt,
                ts_rank_cd(docs.tsv, q.tsq) AS rank
            FROM docs, q
            WHERE docs.tsv @@ q.tsq
            ORDER BY rank DESC, docs.path ASC
            LIMIT ?
            SQL,
            [$json, $query, $limit],
        );

        $hits = [];
        foreach ($rows as $row) {
            if (! $row instanceof stdClass) {
                continue;
            }
            $hits[] = [
                'nodeId' => is_string($row->node_id ?? null) ? $row->node_id : '',
                'locale' => is_string($row->locale ?? null) ? $row->locale : '',
                'path' => is_string($row->path ?? null) ? $row->path : '/',
                'title' => is_string($row->title ?? null) ? $row->title : '',
                'description' => is_string($row->description ?? null) ? $row->description : '',
                'excerpt' => is_string($row->excerpt ?? null) ? $row->excerpt : '',
                'rank' => is_numeric($row->rank ?? null) ? round((float) $row->rank, 6) : 0.0,
            ];
        }

        return $hits;
    }

    /**
     * @return list<PublishedSearchDocument>
     */
    private function loadDocuments(ExecutionContext $ctx, string $targetLocale): array
    {
        if ($this->cache instanceof PageCache && $this->releases instanceof ReleaseRepository) {
            $head = $this->releases->head($ctx);
            if ($head->releaseNo === null) {
                return [];
            }
            $cached = $this->cache->get(self::indexCacheKey($ctx, $head->releaseNo, $targetLocale));
            if (is_array($cached) && is_array($cached['documents'] ?? null)) {
                $docs = [];
                foreach ($cached['documents'] as $entry) {
                    if (! is_array($entry)) {
                        continue;
                    }
                    $id = is_string($entry['id'] ?? null) ? $entry['id'] : '';
                    $scopeId = is_string($entry['scopeId'] ?? null) ? $entry['scopeId'] : '';
                    $locale = is_string($entry['locale'] ?? null) ? $entry['locale'] : '';
                    $visibility = is_string($entry['visibility'] ?? null) ? $entry['visibility'] : 'public';
                    /** @var array<string, mixed> $payload */
                    $payload = is_array($entry['payload'] ?? null) ? $entry['payload'] : [];
                    if ($id !== '' && $scopeId !== '' && $locale !== '') {
                        $docs[] = new PublishedSearchDocument($id, $scopeId, $locale, $visibility, $payload);
                    }
                }

                return $docs;
            }
        }

        return $this->projector->projectActiveRelease($ctx, $targetLocale);
    }
}
