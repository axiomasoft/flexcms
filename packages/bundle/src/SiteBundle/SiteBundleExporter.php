<?php

declare(strict_types=1);

namespace Flex\Bundle\SiteBundle;

use Flex\Bundle\Exceptions\BundleException;
use Flex\Bundle\Persistence\BundleJobRepository;
use Flex\Content\Blueprints\BlueprintRepository;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Dam\Contracts\AssetManager;
use Flex\Forms\FormsRepository;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Media\Usage\PlacementRepository;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Redirects\RedirectRepository;
use Illuminate\Database\ConnectionInterface;
use stdClass;
use ZipArchive;

/**
 * Graph exporter producing self-contained `SiteBundle` v2.0 archives
 * covering blueprints, documents, revisions (+ references), releases, media,
 * routes, forms, and non-secret site settings.
 */
final readonly class SiteBundleExporter
{
    public function __construct(
        private ConnectionInterface $connection,
        private BundleJobRepository $jobs,
        private BlueprintRepository $blueprints,
        private DocumentRepository $documents,
        private AssetManager $assets,
        private PlacementRepository $placements,
        private ReleaseRepository $releases,
        private RedirectRepository $redirects,
        private FormsRepository $forms,
    ) {}

    /**
     * @return array{jobId: string, manifest: BundleManifestV2, sections: array<string, mixed>, blobs: array<string, string>}
     */
    public function export(ExecutionContext $ctx): array
    {
        $exported = $this->exportInternal($ctx, null);

        return [
            'jobId' => $exported['jobId'],
            'manifest' => $exported['manifest'],
            'sections' => $exported['sections'],
            'blobs' => $exported['blobs'],
        ];
    }

    /**
     * @return array{jobId: string, manifest: BundleManifestV2, archivePath: string}
     */
    public function exportToArchive(ExecutionContext $ctx, string $archivePath): array
    {
        $dir = dirname($archivePath);
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new BundleException('archive_dir_failed', 500, "Unable to create directory '{$dir}'.");
        }

        $tempDir = rtrim(sys_get_temp_dir(), '/').'/flexcms_bundle_export_'.bin2hex(random_bytes(8));
        if (! mkdir($tempDir, 0700, true) && ! is_dir($tempDir)) {
            throw new BundleException('temp_dir_failed', 500, "Unable to create temporary export directory '{$tempDir}'.");
        }

        try {
            $exported = $this->exportInternal($ctx, $tempDir);

            $zip = new ZipArchive;
            if ($zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new BundleException('archive_create_failed', 500, "Unable to create SiteBundle archive '{$archivePath}'.");
            }

            $closed = false;
            try {
                $zip->addFromString('manifest.json', $exported['manifest']->toJson());
                foreach (BundleManifestV2::SECTIONS as $section) {
                    $zip->addFromString(
                        "{$section}/data.json",
                        BundleManifestV2::canonicalJson($exported['sections'][$section]),
                    );
                }
                foreach ($exported['blobPaths'] as $fileId => $tempPath) {
                    if (! $zip->addFile($tempPath, "media/blobs/{$fileId}.bin")) {
                        throw new BundleException('archive_add_blob_failed', 500, "Unable to add media blob '{$fileId}' to archive.");
                    }
                }
                // ZipArchive::addFile reads temp files on close(), so close before removing $tempDir.
                $zip->close();
                $closed = true;
            } finally {
                if (! $closed) {
                    $zip->close();
                }
            }

            return [
                'jobId' => $exported['jobId'],
                'manifest' => $exported['manifest'],
                'archivePath' => $archivePath,
            ];
        } finally {
            $this->removeTempDir($tempDir);
        }
    }

    /**
     * @return array{jobId: string, manifest: BundleManifestV2, sections: array<string, mixed>, blobs: array<string, string>, blobPaths: array<string, string>}
     */
    private function exportInternal(ExecutionContext $ctx, ?string $tempDir): array
    {
        $job = $this->jobs->createJob($ctx, 'export', status: 'running');

        try {
            $siteId = $ctx->scope->scopeId;
            $blueprints = $this->blueprints->all($ctx);
            $documents = $this->exportDocuments($ctx->installationId, $siteId);
            $revisions = $this->exportRevisions($ctx, $siteId);
            $releases = $this->exportReleases($ctx);
            [$media, $blobs, $blobPaths] = $this->exportMedia($ctx, $tempDir);
            $routes = $this->exportRoutes($ctx, $releases['headReleaseNo']);
            $forms = $this->exportForms($ctx);
            $settings = $this->exportSettings($ctx->tenantId, $siteId);

            $sections = [
                'blueprints' => $blueprints,
                'documents' => $documents,
                'revisions' => $revisions,
                'releases' => $releases,
                'media' => $media,
                'routes' => $routes,
                'forms' => $forms,
                'settings' => $settings,
            ];

            $digests = [];
            foreach (BundleManifestV2::SECTIONS as $section) {
                $digest = hash('sha256', BundleManifestV2::canonicalJson($sections[$section]));
                $digests[$section] = $digest;
                $this->jobs->recordCursor($job->jobId, $section, $digest);
            }

            $manifest = BundleManifestV2::create(
                sourceInstallationId: $ctx->installationId,
                sourceSiteId: $siteId,
                sectionDigests: $digests,
            );

            $this->jobs->markCompleted($job->jobId, [
                'blueprints' => count($blueprints),
                'documents' => count($documents),
                'revisions' => count($revisions),
                'media' => count($media['files']),
                'placements' => count($media['placements']),
                'forms' => count($forms),
                'settings' => count($settings),
            ], $manifest->bundleDigest);

            return [
                'jobId' => $job->jobId,
                'manifest' => $manifest,
                'sections' => $sections,
                'blobs' => $blobs,
                'blobPaths' => $blobPaths,
            ];
        } catch (\Throwable $e) {
            $this->jobs->markFailed($job->jobId, $e instanceof BundleException ? $e->errorCode : 'export_failed');
            throw $e;
        }
    }

    /** @return list<array<string, mixed>> */
    private function exportDocuments(string $installationId, string $siteId): array
    {
        $docRows = $this->connection->select(
            'SELECT document_id, handle, kind, blueprint_key, parent_id, sort_order, lock_version
               FROM cms_documents
              WHERE installation_id = ? AND site_id = ?
              ORDER BY handle ASC, document_id ASC',
            [$installationId, $siteId],
        );

        $varRows = $this->connection->select(
            'SELECT document_id, locale, slug, title, seo_meta, custom_attrs, status
               FROM cms_document_variants
              WHERE installation_id = ? AND site_id = ?
              ORDER BY document_id ASC, locale ASC',
            [$installationId, $siteId],
        );

        /** @var array<string, list<array<string, mixed>>> $variantsByDoc */
        $variantsByDoc = [];
        foreach ($varRows as $vr) {
            if (! $vr instanceof stdClass || ! is_string($vr->document_id ?? null)) {
                continue;
            }
            $seo = json_decode(is_string($vr->seo_meta ?? null) ? $vr->seo_meta : '{}', true);
            $attrs = json_decode(is_string($vr->custom_attrs ?? null) ? $vr->custom_attrs : '{}', true);
            $variantsByDoc[strtolower($vr->document_id)][] = [
                'locale' => is_string($vr->locale ?? null) ? $vr->locale : '',
                'slug' => is_string($vr->slug ?? null) ? $vr->slug : '',
                'title' => is_string($vr->title ?? null) ? $vr->title : '',
                'seoMeta' => is_array($seo) ? $seo : [],
                'customAttrs' => is_array($attrs) ? $attrs : [],
                'status' => is_string($vr->status ?? null) ? $vr->status : 'draft',
            ];
        }

        /** @var list<array<string, mixed>> $docs */
        $docs = [];
        foreach ($docRows as $dr) {
            if (! $dr instanceof stdClass || ! is_string($dr->document_id ?? null)) {
                continue;
            }
            $docId = strtolower($dr->document_id);
            $docs[] = [
                'documentId' => $docId,
                'handle' => is_string($dr->handle ?? null) ? $dr->handle : '',
                'kind' => is_string($dr->kind ?? null) ? $dr->kind : 'page',
                'blueprintKey' => is_string($dr->blueprint_key ?? null) ? $dr->blueprint_key : null,
                'parentId' => is_string($dr->parent_id ?? null) ? strtolower($dr->parent_id) : null,
                'sortOrder' => is_numeric($dr->sort_order ?? null) ? (int) $dr->sort_order : 0,
                'variants' => $variantsByDoc[$docId] ?? [],
            ];
        }

        return $this->topologicalSortDocuments($docs);
    }

    /**
     * @param  list<array<string, mixed>>  $docs
     * @return list<array<string, mixed>>
     */
    private function topologicalSortDocuments(array $docs): array
    {
        $byId = [];
        foreach ($docs as $doc) {
            $id = is_string($doc['documentId'] ?? null) ? $doc['documentId'] : '';
            $byId[$id] = $doc;
        }

        $ordered = [];
        $visited = [];
        $visiting = [];

        $visit = static function (string $id) use (&$visit, &$byId, &$ordered, &$visited, &$visiting): void {
            if (isset($visited[$id])) {
                return;
            }
            if (isset($visiting[$id])) {
                throw new BundleException('document_cycle', 422, "Cycle detected in cms_documents hierarchy at '{$id}'.");
            }
            $visiting[$id] = true;
            $doc = $byId[$id] ?? null;
            if ($doc !== null) {
                $parentId = is_string($doc['parentId'] ?? null) ? $doc['parentId'] : null;
                if ($parentId !== null && isset($byId[$parentId])) {
                    $visit($parentId);
                }
                $ordered[] = $doc;
            }
            unset($visiting[$id]);
            $visited[$id] = true;
        };

        foreach (array_keys($byId) as $id) {
            $visit($id);
        }

        return $ordered;
    }

    /** @return list<array<string, mixed>> */
    private function exportRevisions(ExecutionContext $ctx, string $siteId): array
    {
        $rows = $this->connection->select(
            'SELECT document_id, locale, revision, format, schema_version, document, author_id, source, document_hash
               FROM cms_revisions
              WHERE installation_id = ? AND site_id = ?
              ORDER BY document_id ASC, locale ASC, revision ASC',
            [$ctx->installationId, $siteId],
        );

        // One map holds one revision per document and locale, so history is read layer by layer.
        $layers = [];
        foreach ($rows as $row) {
            if ($row instanceof stdClass && is_string($row->document_id ?? null) && is_string($row->locale ?? null) && is_numeric($row->revision ?? null)) {
                $layers[(int) $row->revision][strtolower($row->document_id)][$row->locale] = (int) $row->revision;
            }
        }
        $references = array_map(fn (array $layer): array => $this->documents->readReferences($ctx, $layer), $layers);

        $out = [];
        foreach ($rows as $row) {
            if (! $row instanceof stdClass || ! is_string($row->document_id ?? null)) {
                continue;
            }
            $docId = strtolower($row->document_id);
            $locale = is_string($row->locale ?? null) ? $row->locale : '';
            $revNo = is_numeric($row->revision ?? null) ? (int) $row->revision : 1;
            $docDecoded = json_decode(is_string($row->document ?? null) ? $row->document : '{}', true);

            $out[] = [
                'documentId' => $docId,
                'locale' => $locale,
                'revision' => $revNo,
                'format' => is_numeric($row->format ?? null) ? (int) $row->format : 1,
                'schemaVersion' => is_numeric($row->schema_version ?? null) ? (int) $row->schema_version : 1,
                'document' => is_array($docDecoded) ? $docDecoded : [],
                'source' => is_string($row->source ?? null) ? $row->source : 'draft',
                'documentHash' => is_string($row->document_hash ?? null) ? $row->document_hash : '',
                'references' => $references[$revNo][$docId][$locale]->toArray(),
            ];
        }

        return $out;
    }

    /** @return array{headReleaseNo: ?int, activeManifest: ?array<string, mixed>, releases: list<array<string, mixed>>} */
    private function exportReleases(ExecutionContext $ctx): array
    {
        $head = $this->releases->head($ctx);
        $activeManifest = null;
        if ($head->releaseNo !== null) {
            $loaded = $this->releases->load($ctx, $head);
            if ($loaded instanceof Manifest) {
                $activeManifest = $loaded->toArray();
            }
        }

        return [
            'headReleaseNo' => $head->releaseNo,
            'activeManifest' => $activeManifest,
            'releases' => $this->releases->listReleases($ctx),
        ];
    }

    /**
     * @return array{0: array{files: list<array<string, mixed>>, placements: list<array<string, mixed>>}, 1: array<string, string>, 2: array<string, string>}
     */
    private function exportMedia(ExecutionContext $ctx, ?string $tempDir): array
    {
        $files = [];
        $placements = [];
        $blobs = [];
        $blobPaths = [];
        $cursor = null;

        do {
            $page = $this->assets->list($ctx, after: $cursor, limit: 100);
            foreach ($page->items as $asset) {
                $fileId = strtolower($asset->id);
                $stream = $this->assets->openReadStream($ctx, $asset->id);
                if ($tempDir !== null) {
                    $tempPath = "{$tempDir}/{$fileId}.bin";
                    [$blobSha, $sizeBytes] = $this->writeStreamToTempFile($stream, $tempPath);
                    $blobPaths[$fileId] = $tempPath;
                } else {
                    $bytes = is_resource($stream) ? (string) stream_get_contents($stream) : '';
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                    $blobSha = hash('sha256', $bytes);
                    $sizeBytes = strlen($bytes);
                    $blobs[$asset->id] = $bytes;
                }

                $files[] = [
                    'fileId' => $fileId,
                    'originalName' => $asset->slug.'.'.$asset->extension(),
                    'mimeType' => $asset->mimeType,
                    'kind' => $asset->kind,
                    'visibility' => $asset->visibility->value,
                    'altDefault' => $asset->altDefault,
                    'title' => $asset->title,
                    'focalX' => $asset->focalX,
                    'focalY' => $asset->focalY,
                    'tags' => $asset->tags,
                    'sha256' => $blobSha,
                    'sizeBytes' => $sizeBytes,
                ];

                foreach ($this->placements->listForFile($ctx, $asset->id) as $p) {
                    $placements[] = [
                        'placementId' => is_string($p->id ?? null) ? strtolower($p->id) : '',
                        'fileId' => $fileId,
                        'fileVersion' => is_numeric($p->file_version ?? null) ? (int) $p->file_version : 1,
                        'ownerKind' => is_string($p->owner_kind ?? null) ? $p->owner_kind : '',
                        'ownerId' => is_string($p->owner_id ?? null) ? $p->owner_id : '',
                        'slotKey' => is_string($p->slot_key ?? null) ? $p->slot_key : '',
                        'visibility' => is_string($p->visibility ?? null) ? $p->visibility : 'public',
                        'published' => isset($p->first_published_at),
                    ];
                }
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return [['files' => $files, 'placements' => $placements], $blobs, $blobPaths];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function writeStreamToTempFile(mixed $stream, string $tempPath): array
    {
        $target = fopen($tempPath, 'wb');
        if ($target === false) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            throw new BundleException('temp_blob_write_failed', 500, "Unable to open temporary blob file '{$tempPath}'.");
        }

        $hashCtx = hash_init('sha256');
        $sizeBytes = 0;

        try {
            if (is_resource($stream)) {
                while (! feof($stream)) {
                    $chunk = fread($stream, 65_536);
                    if ($chunk === false) {
                        throw new BundleException('blob_stream_read_failed', 500, 'Failed reading media asset stream.');
                    }
                    if ($chunk === '') {
                        continue;
                    }
                    hash_update($hashCtx, $chunk);
                    $written = fwrite($target, $chunk);
                    if ($written !== strlen($chunk)) {
                        throw new BundleException('temp_blob_write_failed', 500, "Failed writing temporary blob file '{$tempPath}'.");
                    }
                    $sizeBytes += strlen($chunk);
                }
            }
        } finally {
            fclose($target);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return [hash_final($hashCtx), $sizeBytes];
    }

    private function removeTempDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $entries = scandir($dir);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $dir.'/'.$entry;
                if (is_file($path) || is_link($path)) {
                    unlink($path);
                }
            }
        }
        rmdir($dir);
    }

    /** @return array{compiled: list<array<string, mixed>>, redirects: list<array<string, mixed>>} */
    private function exportRoutes(ExecutionContext $ctx, ?int $headReleaseNo): array
    {
        $compiled = $headReleaseNo !== null ? $this->releases->listRoutesForRelease($ctx, $headReleaseNo) : [];
        $redirects = $this->redirects->listAll($ctx);

        return [
            'compiled' => $compiled,
            'redirects' => $redirects,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function exportForms(ExecutionContext $ctx): array
    {
        $out = [];
        foreach ($this->forms->listForms($ctx) as $form) {
            $out[] = [
                'id' => strtolower($form->id),
                'handle' => $form->handle,
                'title' => $form->title,
                'schemaJson' => $form->schemaJson,
                'retentionDays' => $form->retentionDays,
                'notifyConfig' => $form->notifyConfig,
                'webhookEvent' => $form->webhookEvent,
                'isActive' => $form->isActive,
            ];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function exportSettings(string $tenantId, string $siteId): array
    {
        $rows = $this->connection->select(
            "SELECT namespace, setting_key, value_json, public_safe, autoload
               FROM sys_settings
              WHERE scope_type = 'site'
                AND tenant_id = ?::uuid
                AND scope_id = ?::uuid
                AND is_secret = false
              ORDER BY namespace ASC, setting_key ASC",
            [$tenantId, $siteId],
        );

        $out = [];
        foreach ($rows as $row) {
            if (! $row instanceof stdClass) {
                continue;
            }
            $value = json_decode(is_string($row->value_json ?? null) ? $row->value_json : 'null', true);
            $out[] = [
                'namespace' => is_string($row->namespace ?? null) ? $row->namespace : '',
                'settingKey' => is_string($row->setting_key ?? null) ? $row->setting_key : '',
                'value' => $value,
                'publicSafe' => (bool) ($row->public_safe ?? false),
                'autoload' => (bool) ($row->autoload ?? false),
            ];
        }

        return $out;
    }
}
