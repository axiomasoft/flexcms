<?php

declare(strict_types=1);

namespace FlexCMS\Migrate\Importers;

use Closure;
use FlexCMS\Content\Documents\DocumentManager;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Editing\DocumentDraftPatch;
use FlexCMS\Content\Editing\RevisionRequest;
use FlexCMS\Content\Editing\SaveDraft;
use FlexCMS\Content\Editing\SealRevision;
use FlexCMS\Dam\Contracts\AssetManager;
use FlexCMS\Dam\Data\AssetUpload;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Migrate\Data\ImportReport;
use FlexCMS\Migrate\Data\MigrationCursor;
use FlexCMS\Migrate\Exceptions\MigrateException;
use FlexCMS\Migrate\Internal\HtmlToMarkdown;
use FlexCMS\Migrate\Persistence\MigrationJobRepository;
use FlexCMS\Publication\Redirects\RedirectRepository;
use SimpleXMLElement;

/**
 * Resumable WordPress WXR (1.2) importer backed by `mig_jobs` and `mig_cursors`.
 * Imports attachments, posts/pages, taxonomies, and 301 redirect map.
 */
final readonly class WordPressWxrImporter
{
    private const string WP_NS = 'http://wordpress.org/export/1.2/';

    private const string CONTENT_NS = 'http://purl.org/rss/1.0/modules/content/';

    public function __construct(
        private MigrationJobRepository $jobs,
        private DocumentManager $documents,
        private SaveDraft $saveDraft,
        private SealRevision $sealRevision,
        private AssetManager $assets,
        private RedirectRepository $redirects,
    ) {}

    /**
     * @param  ?Closure(string): array{filename: string, mime: string, bytes: string}  $mediaFetcher
     * @param  ?Closure(string, string, int): void  $onStep  Optional callback (entityKind, externalId, processedCount) for interruption testing
     */
    public function import(
        ExecutionContext $ctx,
        Principal $actor,
        string $wxrXml,
        ?string $jobId = null,
        ?Closure $mediaFetcher = null,
        ?Closure $onStep = null,
    ): ImportReport {
        $prevUseErrors = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($wxrXml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prevUseErrors);
        }

        if (! $xml instanceof SimpleXMLElement || ! isset($xml->channel)) {
            throw new MigrateException('invalid_wxr_xml', 422, 'Input is not a valid WordPress WXR document.');
        }

        $resumed = $jobId !== null && $jobId !== '';
        $job = $this->jobs->requireOrStartJob($ctx, 'wordpress_wxr', 'import', $actor->principalId(), $jobId, hash('sha256', $wxrXml));

        $counts = [
            'attachments' => 0,
            'posts' => 0,
            'taxonomies' => 0,
            'redirects' => 0,
        ];
        $skipped = 0;
        $processed = 0;
        $warnings = [];

        try {
            $items = [];
            $itemNodes = $xml->channel->item;
            if ($itemNodes instanceof SimpleXMLElement) {
                foreach ($itemNodes as $item) {
                    $items[] = $item;
                }
            }

            // Pass 1: attachments first so posts can reference local file IDs
            foreach ($items as $item) {
                $wp = $item->children(self::WP_NS);
                if (! $wp instanceof SimpleXMLElement) {
                    continue;
                }
                $postType = trim((string) $wp->post_type);
                if ($postType !== 'attachment') {
                    continue;
                }
                $wpId = trim((string) $wp->post_id);
                if ($wpId === '') {
                    continue;
                }
                if ($this->jobs->findCursor($job->id, 'wp_attachment', $wpId) instanceof MigrationCursor) {
                    $skipped++;

                    continue;
                }

                $url = trim((string) $wp->attachment_url);
                if ($mediaFetcher instanceof Closure && $url !== '') {
                    $fetched = $mediaFetcher($url);
                    $record = $this->assets->upload($ctx, new AssetUpload(
                        requestKey: "wxr-{$job->id}-{$wpId}",
                        originalName: $fetched['filename'],
                        bytes: $fetched['bytes'],
                        declaredMimeType: $fetched['mime'],
                        kind: 'attachment',
                        title: trim((string) $item->title),
                        uploadedBy: $actor->principalId(),
                    ));
                    $localId = $record->id;
                    $payloadHash = hash('sha256', $fetched['bytes']);
                } else {
                    $localId = 'skipped:'.$wpId;
                    $payloadHash = hash('sha256', $url);
                    $warnings[] = "attachment:{$wpId}:no_media_fetcher";
                }

                $this->jobs->recordCursor($job->id, 'wp_attachment', $wpId, $localId, $payloadHash);
                $counts['attachments']++;
                $processed++;
                if ($onStep instanceof Closure) {
                    $onStep('wp_attachment', $wpId, $processed);
                }
            }

            // Pass 2: posts, pages, taxonomies, and 301 redirect map
            foreach ($items as $item) {
                $wp = $item->children(self::WP_NS);
                if (! $wp instanceof SimpleXMLElement) {
                    continue;
                }
                $postType = trim((string) $wp->post_type);
                if (! in_array($postType, ['post', 'page'], true)) {
                    continue;
                }
                $wpId = trim((string) $wp->post_id);
                if ($wpId === '') {
                    continue;
                }

                $contentNs = $item->children(self::CONTENT_NS);
                $title = trim((string) $item->title);
                $rawSlug = trim((string) $wp->post_name);
                $slug = $this->sanitizeSlug($rawSlug !== '' ? $rawSlug : "wp-{$wpId}");
                $handle = $this->sanitizeHandle("wp-{$postType}-{$wpId}-{$slug}");
                $bodyHtml = $contentNs instanceof SimpleXMLElement ? (string) $contentNs->encoded : '';
                $link = trim((string) $item->link);
                $status = trim((string) $wp->status) === 'publish' ? 'published' : 'draft';

                $taxonomies = [];
                $catNodes = $item->category;
                if ($catNodes instanceof SimpleXMLElement) {
                    foreach ($catNodes as $cat) {
                        $attrs = $cat->attributes();
                        $domain = $attrs instanceof SimpleXMLElement ? trim((string) $attrs['domain']) : 'category';
                        $niceName = $attrs instanceof SimpleXMLElement ? trim((string) $attrs['nicename']) : '';
                        $label = trim((string) $cat);
                        $termSlug = $niceName !== '' ? $niceName : $this->sanitizeSlug($label);
                        $taxonomies[$domain][] = ['slug' => $termSlug, 'name' => $label];

                        $taxExtId = "{$domain}:{$termSlug}";
                        if (! $this->jobs->findCursor($job->id, 'wp_taxonomy', $taxExtId) instanceof MigrationCursor) {
                            $this->jobs->recordCursor($job->id, 'wp_taxonomy', $taxExtId, $termSlug, hash('sha256', "{$domain}|{$termSlug}|{$label}"));
                            $counts['taxonomies']++;
                        }
                    }
                }

                $postCursor = $this->jobs->findCursor($job->id, 'wp_post', $wpId);
                if ($postCursor instanceof MigrationCursor) {
                    $skipped++;

                    continue;
                }

                $created = $this->documents->create(
                    ctx: $ctx,
                    handle: $handle,
                    kind: NodeKind::Page,
                    locale: $ctx->locale,
                    slug: $slug,
                    title: $title !== '' ? $title : $slug,
                    seoMeta: ['title' => $title !== '' ? $title : $slug, 'index' => $status === 'published'],
                    customAttrs: [
                        'wpPostId' => $wpId,
                        'wpPostType' => $postType,
                        'taxonomies' => $taxonomies,
                    ],
                    status: $status,
                );
                $docId = is_string($created['documentId'] ?? null) ? $created['documentId'] : '';

                $markdown = HtmlToMarkdown::convert($bodyHtml, $title !== '' ? $title : $slug);
                $docPayload = [
                    'format' => 1,
                    'schemaVersion' => 1,
                    'slug' => $slug,
                    'seo' => ['title' => $title !== '' ? $title : $slug, 'index' => $status === 'published'],
                    'slots' => [
                        'main' => [
                            [
                                'instance' => "wp-body-{$wpId}",
                                'type' => 'core.rich-text',
                                'schemaVersion' => 1,
                                'overrides' => [
                                    'markdown' => $markdown,
                                ],
                            ],
                        ],
                    ],
                ];

                $draft = $this->saveDraft->handle(
                    ctx: $ctx,
                    patch: new DocumentDraftPatch($docId, $ctx->locale, 0, "wxr-{$job->id}-{$wpId}", $docPayload),
                    principal: $actor,
                );
                $this->sealRevision->handle(
                    ctx: $ctx,
                    request: new RevisionRequest($docId, $ctx->locale, $draft->version, 'wordpress_wxr'),
                    principal: $actor,
                );

                $this->jobs->recordCursor($job->id, 'wp_post', $wpId, $docId, hash('sha256', "{$wpId}|{$slug}|{$bodyHtml}"));
                $counts['posts']++;

                // Record 301 redirect if legacy URL path differs from normalized target slug path
                $oldPath = $this->extractPath($link);
                $newPath = '/'.$slug;
                if (! in_array($oldPath, [null, '', $newPath], true)) {
                    $redirExt = "{$ctx->locale}:{$oldPath}";
                    if (! $this->jobs->findCursor($job->id, 'wp_redirect', $redirExt) instanceof MigrationCursor) {
                        $this->redirects->upsert($ctx, $oldPath, $newPath, 301, true, $ctx->locale);
                        $this->jobs->recordCursor($job->id, 'wp_redirect', $redirExt, $newPath, hash('sha256', "{$oldPath}->{$newPath}"));
                        $counts['redirects']++;
                    }
                }

                $processed++;
                if ($onStep instanceof Closure) {
                    $onStep('wp_post', $wpId, $processed);
                }
            }

            $this->jobs->markCompleted($job->id, $counts + ['skippedByCursor' => $skipped]);

            return new ImportReport(
                jobId: $job->id,
                sourceKind: 'wordpress_wxr',
                resumed: $resumed,
                counts: $counts,
                skippedByCursor: $skipped,
                warnings: $warnings,
            );
        } catch (\Throwable $e) {
            $this->jobs->markFailed($job->id, $e instanceof MigrateException ? $e->errorCode : 'wxr_import_interrupted', $counts + ['skippedByCursor' => $skipped]);
            throw $e;
        }
    }

    private function sanitizeSlug(string $raw): string
    {
        $slug = strtolower(trim($raw));
        $slug = (string) preg_replace('/[^a-z0-9-]+/', '-', $slug);
        $slug = trim($slug, '-');

        return $slug !== '' ? substr($slug, 0, 120) : 'post';
    }

    private function sanitizeHandle(string $raw): string
    {
        $handle = strtolower(trim($raw));
        $handle = (string) preg_replace('/[^a-z0-9_-]+/', '-', $handle);
        $handle = trim($handle, '-');

        return $handle !== '' ? substr($handle, 0, 96) : 'wp-item';
    }

    private function extractPath(string $url): ?string
    {
        if ($url === '') {
            return null;
        }
        $path = parse_url($url, PHP_URL_PATH);
        if (! is_string($path) || $path === '' || $path === '/') {
            return null;
        }
        $trimmed = '/'.trim($path, '/');

        return $trimmed === '/' ? null : $trimmed;
    }
}
