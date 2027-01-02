<?php

declare(strict_types=1);

namespace Flex\Bundle\SiteBundle;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Bundle\Data\ArchiveLimits;
use Flex\Bundle\Exceptions\BundleException;
use Flex\Bundle\Persistence\BundleJobRepository;
use Flex\Content\Blueprints\BlueprintRepository;
use Flex\Content\Blueprints\Compiler\CompileType;
use Flex\Content\Blueprints\Field;
use Flex\Content\Blueprints\TypeDefinition;
use Flex\Content\Documents\DocumentManager;
use Flex\Content\Documents\DocumentVariantUpdate;
use Flex\Content\Documents\NewDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\ReferenceEntry;
use Flex\Content\Documents\ReferenceSet;
use Flex\Content\ImportRevision;
use Flex\Dam\Contracts\AssetManager;
use Flex\Dam\Data\AssetRecord;
use Flex\Dam\Data\AssetUpload;
use Flex\Dam\Enums\AssetStatus;
use Flex\Dam\Enums\AssetVisibility;
use Flex\Dam\Exceptions\MediaNotFoundException;
use Flex\Forms\Data\NewForm;
use Flex\Forms\FormsRepository;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Messaging\EventOutbox;
use Flex\Foundation\Settings\CascadeSettingsStore;
use Flex\Foundation\Settings\SettingsScope;
use Flex\Media\Usage\PlacementRepository;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\ExpectedHead;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\RouteEntry;
use Flex\Publication\Data\RouteMap;
use Flex\Publication\Events\PublicationReleased;
use Flex\Publication\Redirects\RedirectRepository;
use Generator;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Graph importer for `SiteBundle` v2.0 archives.
 * Enforces archive size limits and SHA-256 verification of all sections and streamed blobs
 * before any write, persists the remapped UUIDv7 map and completed sections in `bnd_jobs`
 * for atomic per-section execution and restartability, verifies exact `cms_references`
 * multiset parity before creating the first Release, and records progress in `bnd_cursors`.
 *
 * @phpstan-type PlacementRow array{placementId: string, fileId: string, ownerId: string, ...}
 */
final readonly class SiteBundleImporter
{
    private const int STREAM_CHUNK_BYTES = 65_536;

    public function __construct(
        private BundleJobRepository $jobs,
        private BlueprintRepository $blueprints,
        private CompileType $compileType,
        private DocumentManager $documents,
        private ImportRevision $importRevision,
        private AssetManager $assets,
        private PlacementRepository $placements,
        private ReleaseRepository $releases,
        private RedirectRepository $redirects,
        private FormsRepository $forms,
        private CascadeSettingsStore $settings,
        private BundleAccess $access,
        private ArchiveLimits $limits = new ArchiveLimits,
        private ?EventOutbox $outbox = null,
    ) {}

    /**
     * Read-only archive integrity check verifying declared size limits, `manifest.json`,
     * all 8 section SHA-256 digests, and streamed media blob SHA-256 digests without
     * mutating the database.
     *
     * @return array{manifest: BundleManifestV2, sectionCounts: array<string, int>, blobCount: int}
     */
    public function verifyArchive(string $archivePath): array
    {
        [$manifest, $sections, $blobCount] = $this->readAndVerifyArchive($archivePath, null);

        $sectionCounts = [];
        foreach (BundleManifestV2::SECTIONS as $section) {
            $value = $sections[$section] ?? [];
            $sectionCounts[$section] = is_array($value) ? count($value) : 0;
        }

        return [
            'manifest' => $manifest,
            'sectionCounts' => $sectionCounts,
            'blobCount' => $blobCount,
        ];
    }

    /**
     * @param  ?callable(string): void  $afterSection
     */
    public function importFromArchive(
        ExecutionContext $ctx,
        Principal $actor,
        string $archivePath,
        ?string $jobId = null,
        ?callable $afterSection = null,
        ?string $approvedDigest = null,
    ): SiteBundleImportReport {
        $this->access->assertImport($ctx, $actor, publish: true);
        $tempDir = rtrim(sys_get_temp_dir(), '/').'/flexcms_bundle_import_'.bin2hex(random_bytes(8));
        try {
            [$manifest, $sections, , $blobPaths] = $this->readAndVerifyArchive($archivePath, $tempDir);

            return $this->runImport(
                ctx: $ctx,
                actor: $actor,
                digest: $manifest->bundleDigest,
                approvedDigest: $approvedDigest,
                sections: $sections,
                blobPaths: $blobPaths,
                jobId: $jobId,
                afterSection: $afterSection,
            );
        } finally {
            $this->removeTempDir($tempDir);
        }
    }

    /**
     * @return array{0: BundleManifestV2, 1: array<string, mixed>, 2: int, 3: array<string, string>}
     */
    private function readAndVerifyArchive(string $archivePath, ?string $tempDir): array
    {
        if (! is_file($archivePath)) {
            throw new BundleException('archive_missing', 404, "SiteBundle archive not found: '{$archivePath}'.");
        }

        $zip = new ZipArchive;
        if ($zip->open($archivePath, ZipArchive::CHECKCONS) !== true) {
            throw new BundleException('archive_corrupt', 422, "Failed to open SiteBundle archive '{$archivePath}'.");
        }

        try {
            // Check declared sizes BEFORE reading manifest, extracting any entry, or writing to DB.
            $this->assertDeclaredArchiveWithinLimits($zip);

            $totalReadBytes = 0;
            $rawManifest = $this->readZipEntryBounded($zip, 'manifest.json', $this->limits->maxSectionBytes, $totalReadBytes);
            $manifestArr = json_decode($rawManifest, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($manifestArr)) {
                throw new BundleException('manifest_invalid', 422, 'manifest.json must decode to an object.');
            }
            $manifest = BundleManifestV2::fromArray($this->stringKeyMap($manifestArr));

            $sections = [];
            foreach (BundleManifestV2::SECTIONS as $section) {
                $rawSection = $this->readZipEntryBounded($zip, "{$section}/data.json", $this->limits->maxSectionBytes, $totalReadBytes);
                // Verify raw canonical SHA-256 BEFORE any database mutation!
                $manifest->verifySection($section, $rawSection);
                $decoded = json_decode($rawSection, true, flags: JSON_THROW_ON_ERROR);
                $sections[$section] = $decoded;
            }

            $mediaSection = is_array($sections['media'] ?? null) ? $sections['media'] : [];
            $mediaFiles = is_array($mediaSection['files'] ?? null) ? $mediaSection['files'] : [];
            $this->assertDeclaredMediaSizesWithinLimits($mediaFiles, $totalReadBytes);

            if ($tempDir !== null && $mediaFiles !== [] && ! is_dir($tempDir) && ! mkdir($tempDir, 0700, true) && ! is_dir($tempDir)) {
                throw new BundleException('temp_dir_failed', 500, "Unable to create temporary import directory '{$tempDir}'.");
            }

            $blobCount = 0;
            $blobPaths = [];
            foreach ($mediaFiles as $fileMeta) {
                if (! is_array($fileMeta) || ! is_string($fileMeta['fileId'] ?? null)) {
                    continue;
                }
                $oldFileId = strtolower($fileMeta['fileId']);
                if (! Str::isUuid($oldFileId)) {
                    throw new BundleException('invalid_file_id', 422, 'Invalid media file identifier.');
                }
                $expectedSha = is_string($fileMeta['sha256'] ?? null) ? $fileMeta['sha256'] : '';
                if ($expectedSha === '') {
                    throw new BundleException('blob_digest_mismatch', 422, "Missing expected SHA-256 for media blob '{$oldFileId}'.");
                }
                $entryName = "media/blobs/{$oldFileId}.bin";
                $targetPath = $tempDir !== null ? "{$tempDir}/{$oldFileId}.bin" : null;
                $actualSha = $this->streamAndHashZipBlob($zip, $entryName, $oldFileId, $targetPath, $totalReadBytes);
                if (! hash_equals($expectedSha, $actualSha)) {
                    throw new BundleException('blob_digest_mismatch', 422, "SHA-256 mismatch for media blob '{$oldFileId}'.");
                }
                if ($targetPath !== null) {
                    $blobPaths[$oldFileId] = $targetPath;
                }
                $blobCount++;
            }
        } finally {
            $zip->close();
        }

        return [$manifest, $sections, $blobCount, $blobPaths];
    }

    private function assertDeclaredArchiveWithinLimits(ZipArchive $zip): void
    {
        $totalDeclaredBytes = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (! is_array($stat)) {
                throw new BundleException('archive_corrupt', 422, "Unable to inspect archive entry #{$i}.");
            }
            $name = $stat['name'];
            $rawSize = $stat['size'];
            if ($rawSize < 0) {
                throw new BundleException('archive_corrupt', 422, "Invalid declared size for archive entry '{$name}'.");
            }

            if ($name === 'manifest.json' || str_ends_with($name, '/data.json')) {
                if ($rawSize > $this->limits->maxSectionBytes) {
                    throw new BundleException(
                        'archive_size_limit_exceeded',
                        413,
                        "Archive entry '{$name}' exceeds maxSectionBytes limit ({$rawSize} > {$this->limits->maxSectionBytes}).",
                        ['entry' => $name, 'declaredBytes' => $rawSize, 'maxSectionBytes' => $this->limits->maxSectionBytes],
                    );
                }
            } elseif (str_starts_with($name, 'media/blobs/') && $rawSize > $this->limits->maxBlobBytes) {
                throw new BundleException(
                    'archive_size_limit_exceeded',
                    413,
                    "Archive blob '{$name}' exceeds maxBlobBytes limit ({$rawSize} > {$this->limits->maxBlobBytes}).",
                    ['entry' => $name, 'declaredBytes' => $rawSize, 'maxBlobBytes' => $this->limits->maxBlobBytes],
                );
            }

            $totalDeclaredBytes += $rawSize;
            if ($totalDeclaredBytes > $this->limits->maxUnpackedBytes) {
                throw new BundleException(
                    'archive_size_limit_exceeded',
                    413,
                    "Archive unpacked size exceeds maxUnpackedBytes limit ({$totalDeclaredBytes} > {$this->limits->maxUnpackedBytes}).",
                    ['declaredBytes' => $totalDeclaredBytes, 'maxUnpackedBytes' => $this->limits->maxUnpackedBytes],
                );
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $mediaFiles
     */
    private function assertDeclaredMediaSizesWithinLimits(array $mediaFiles, int $baseBytes): void
    {
        $totalDeclared = $baseBytes;
        foreach ($mediaFiles as $fileMeta) {
            if (! is_array($fileMeta)) {
                continue;
            }
            $sizeBytes = $fileMeta['sizeBytes'] ?? null;
            if (! is_int($sizeBytes)) {
                continue;
            }
            $fileId = is_string($fileMeta['fileId'] ?? null) ? strtolower($fileMeta['fileId']) : '';
            if ($sizeBytes < 0) {
                throw new BundleException('archive_corrupt', 422, "Invalid declared sizeBytes for media blob '{$fileId}'.");
            }
            if ($sizeBytes > $this->limits->maxBlobBytes) {
                throw new BundleException(
                    'archive_size_limit_exceeded',
                    413,
                    "Declared media blob '{$fileId}' exceeds maxBlobBytes limit ({$sizeBytes} > {$this->limits->maxBlobBytes}).",
                    ['fileId' => $fileId, 'declaredBytes' => $sizeBytes, 'maxBlobBytes' => $this->limits->maxBlobBytes],
                );
            }
            $totalDeclared += $sizeBytes;
            if ($totalDeclared > $this->limits->maxUnpackedBytes) {
                throw new BundleException(
                    'archive_size_limit_exceeded',
                    413,
                    "Declared media payload exceeds maxUnpackedBytes limit ({$totalDeclared} > {$this->limits->maxUnpackedBytes}).",
                    ['declaredBytes' => $totalDeclared, 'maxUnpackedBytes' => $this->limits->maxUnpackedBytes],
                );
            }
        }
    }

    private function readZipEntryBounded(ZipArchive $zip, string $entryName, int $maxEntryBytes, int &$totalReadBytes): string
    {
        $stream = $zip->getStream($entryName);
        if (! is_resource($stream)) {
            $code = $entryName === 'manifest.json' ? 'manifest_missing' : 'section_missing';
            throw new BundleException($code, 422, "Archive is missing '{$entryName}'.");
        }

        $chunks = '';
        $entryBytes = 0;

        try {
            while (! feof($stream)) {
                $chunk = fread($stream, self::STREAM_CHUNK_BYTES);
                if ($chunk === false) {
                    throw new BundleException('archive_corrupt', 422, "Failed reading archive entry '{$entryName}'.");
                }
                if ($chunk === '') {
                    continue;
                }
                $len = strlen($chunk);
                $entryBytes += $len;
                $totalReadBytes += $len;
                if ($entryBytes > $maxEntryBytes) {
                    throw new BundleException(
                        'archive_size_limit_exceeded',
                        413,
                        "Archive entry '{$entryName}' exceeds size limit ({$entryBytes} > {$maxEntryBytes}).",
                        ['entry' => $entryName, 'maxEntryBytes' => $maxEntryBytes],
                    );
                }
                if ($totalReadBytes > $this->limits->maxUnpackedBytes) {
                    throw new BundleException(
                        'archive_size_limit_exceeded',
                        413,
                        "Archive unpacked size exceeds maxUnpackedBytes limit ({$totalReadBytes} > {$this->limits->maxUnpackedBytes}).",
                        ['maxUnpackedBytes' => $this->limits->maxUnpackedBytes],
                    );
                }
                $chunks .= $chunk;
            }
        } finally {
            fclose($stream);
        }

        return $chunks;
    }

    private function streamAndHashZipBlob(
        ZipArchive $zip,
        string $entryName,
        string $oldFileId,
        ?string $targetPath,
        int &$totalReadBytes,
    ): string {
        $stream = $zip->getStream($entryName);
        if (! is_resource($stream)) {
            throw new BundleException('blob_missing', 422, "Archive is missing media blob for '{$oldFileId}'.");
        }

        $target = null;
        if ($targetPath !== null) {
            $target = fopen($targetPath, 'wb');
            if ($target === false) {
                fclose($stream);
                throw new BundleException('temp_blob_write_failed', 500, "Unable to open temporary blob file '{$targetPath}'.");
            }
        }

        $hashCtx = hash_init('sha256');
        $entryBytes = 0;

        try {
            while (! feof($stream)) {
                $chunk = fread($stream, self::STREAM_CHUNK_BYTES);
                if ($chunk === false) {
                    throw new BundleException('archive_corrupt', 422, "Failed reading media blob '{$oldFileId}'.");
                }
                if ($chunk === '') {
                    continue;
                }
                $len = strlen($chunk);
                $entryBytes += $len;
                $totalReadBytes += $len;
                if ($entryBytes > $this->limits->maxBlobBytes) {
                    throw new BundleException(
                        'archive_size_limit_exceeded',
                        413,
                        "Media blob '{$oldFileId}' exceeds maxBlobBytes limit ({$entryBytes} > {$this->limits->maxBlobBytes}).",
                        ['fileId' => $oldFileId, 'maxBlobBytes' => $this->limits->maxBlobBytes],
                    );
                }
                if ($totalReadBytes > $this->limits->maxUnpackedBytes) {
                    throw new BundleException(
                        'archive_size_limit_exceeded',
                        413,
                        "Archive unpacked size exceeds maxUnpackedBytes limit ({$totalReadBytes} > {$this->limits->maxUnpackedBytes}).",
                        ['maxUnpackedBytes' => $this->limits->maxUnpackedBytes],
                    );
                }
                hash_update($hashCtx, $chunk);
                if ($target !== null) {
                    $written = fwrite($target, $chunk);
                    if ($written !== $len) {
                        throw new BundleException('temp_blob_write_failed', 500, "Failed writing temporary blob file '{$targetPath}'.");
                    }
                }
            }
        } finally {
            fclose($stream);
            if ($target !== null) {
                fclose($target);
            }
        }

        return hash_final($hashCtx);
    }

    /**
     * Only the archive reader supplies these sections and staged blobs, after verifying every digest.
     *
     * @param  array<string, mixed>  $sections
     * @param  array<string, string>  $blobPaths
     * @param  ?callable(string): void  $afterSection
     */
    private function runImport(
        ExecutionContext $ctx,
        Principal $actor,
        string $digest,
        ?string $approvedDigest,
        array $sections,
        array $blobPaths,
        ?string $jobId,
        ?callable $afterSection,
    ): SiteBundleImportReport {
        $media = is_array($sections['media']) ? $sections['media'] : [];
        $placements = $this->rows($media['placements'] ?? null);
        // V2 loses placement revocations. A previously published flag cannot grant page image access.
        foreach ($placements as $placement) {
            if (is_array($placement) && (($placement['ownerKind'] ?? null) === 'page'
                || (is_string($placement['slotKey'] ?? null) && str_starts_with($placement['slotKey'], 'p1:')))) {
                throw new BundleException('unverified_page_placement', 422, 'This bundle cannot restore page image permissions.');
            }
        }
        foreach ($this->rows($sections['releases']['activeManifest']['placements'] ?? null) as $entry) {
            if (! is_string($entry)) {
                throw new BundleException('unverified_page_placement', 422, 'Page grants cannot be imported.');
            }
        }
        $files = $this->rows($media['files'] ?? null);
        foreach ($files as $meta) {
            if (is_array($meta) && is_string($meta['fileId'] ?? null)) {
                if (($meta['mimeType'] ?? null) === 'image/svg+xml') {
                    throw new BundleException('unsupported_bundle_media', 422, 'V2 import does not accept SVG files.');
                }
                if (($meta['kind'] ?? null) === AssetUpload::PAGE_IMAGE) {
                    throw new BundleException('unverified_page_placement', 422, 'Editor uploads cannot be imported.');
                }
                $id = strtolower($meta['fileId']);
                if (! isset($blobPaths[$id]) || ! is_file($blobPaths[$id])) {
                    throw new BundleException('blob_missing', 422, "Missing staged media blob '{$id}'.");
                }
            }
        }

        if ($approvedDigest === null || ! hash_equals($digest, $approvedDigest)) {
            throw new BundleException('unapproved_bundle', 409, 'Require the exact digest approved for publication at the destination.');
        }
        $this->assertPublishedRevisions($sections, $files, $placements);
        $authorize = fn () => $this->access->assertImport($ctx, $actor, publish: true);
        $documents = $this->rows($sections['documents']);
        $forms = $this->rows($sections['forms']);
        $routes = is_array($sections['routes']) ? $sections['routes'] : [];
        [$job, $progress] = $this->jobs->db()->transaction(function () use ($ctx, $actor, $jobId, $digest, $afterSection, $authorize, $documents, $forms, $files): array {
            $authorize();
            $job = $this->jobs->requireOrStartJob($ctx, 'import', $jobId, $digest);
            $progress = new ImportProgress($this->jobs, $job, $digest, $afterSection === null ? null : $afterSection(...),
                $authorize, $ctx, $actor->principalId());
            if (isset($job->report['privateCheckpoint']['completedSections']['media'])) {
                $this->lockPrivateCopies($ctx, $progress->ids, $files);
            }
            if ($job->status !== 'completed') {
                if ($this->releases->head($ctx)->releaseNo !== null) {
                    throw new BundleException('target_site_not_empty', 409, 'Target site already has a published release.');
                }
                $progress->reserveIds($documents, $forms);
            }
            $authorize();

            return [$job, $progress];
        });
        if ($job->status === 'completed') {
            return $progress->report();
        }
        $jobId = $job->jobId;
        $ids = $progress->ids;
        foreach ($documents as $doc) {
            if (is_array($doc) && is_string($doc['handle'] ?? null) && ! $ids->has('document', $doc['handle'])) {
                $ids->preserveHandle($doc['handle']);
            }
        }
        try {
            $progress->commitSection('blueprints', $this->importBlueprints($ctx, $this->rows($sections['blueprints'])));
            $progress->commitSection('media', $this->importMediaFiles($ctx, $jobId, $actor, $files, $blobPaths, $ids));
            $progress->commitSection('documents', $this->importDocuments($ctx, $documents, $ids));
            $progress->commitSection('revisions', $this->importRevisionsAndVerifyReferences(
                $ctx, $jobId, $actor, $this->rows($sections['revisions']), $progress,
            ));
            $progress->commitSection('placements', $this->importPlacements($ctx, $placements, $ids));
            $progress->commitSection('forms', $this->importForms($ctx, $forms, $ids));
            $progress->commitSection('routes', $this->importRedirects($ctx, $this->rows($routes['redirects'] ?? null)));
            $progress->commitSection('settings', $this->importSettings($ctx, $this->rows($sections['settings'])));

            // The release, its cursor and the terminal checkpoint must commit together.
            $needsRelease = ! $progress->hasReleaseCheckpoint();
            $report = $this->jobs->db()->transaction(function () use ($ctx, $actor, $jobId, $sections, $routes, $progress, $needsRelease, $files): SiteBundleImportReport {
                $progress->assertCurrent();
                if (! $needsRelease) {
                    return $progress->markCompleted();
                }

                // Follow the publisher's lock order. A media checkpoint can predate a deletion or policy change.
                if ($this->releases->lockHead($ctx)->releaseNo !== null) {
                    throw new BundleException('target_site_not_empty', 409, 'Target site already has a published release.');
                }
                $this->lockPrivateCopies($ctx, $progress->ids, $files);
                $this->access->assertImport($ctx, $actor, publish: true);
                $releaseNo = $this->publishInitialRelease(
                    ctx: $ctx,
                    actor: $actor,
                    jobId: $jobId,
                    releaseSection: is_array($sections['releases']) ? $this->stringKeyMap($sections['releases']) : [],
                    compiledRoutes: $this->rows($routes['compiled'] ?? null),
                    latestRevisions: $progress->latestRevisions,
                    remapper: $progress->ids,
                );
                $this->access->assertImport($ctx, $actor, publish: true);
                $this->jobs->recordCursor($jobId, 'releases', $releaseNo !== null ? "r{$releaseNo}" : 'none');

                return $progress->markCompleted($releaseNo);
            });
        } catch (\Throwable $e) {
            if (! $e instanceof BundleException || $e->errorCode !== 'stale_checkpoint') {
                $progress->markFailed($e instanceof BundleException ? $e->errorCode : 'import_failed');
            }
            throw $e;
        }

        // A lost completion notification must never reopen a committed job.
        if ($needsRelease && $afterSection !== null) {
            $afterSection('releases');
        }

        return $report;
    }

    /**
     * @param  list<mixed>  $rows
     * @return array<string, true>
     */
    private function sourceIds(array $rows, string $key): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $id = is_array($row) ? $row[$key] ?? null : null;
            if (! is_string($id) || ! Str::isUuid($id) || $id !== strtolower($id) || isset($ids[$id])) {
                throw new BundleException('invalid_id_map', 422, 'Each imported object must have a unique canonical UUID.');
            }
            $ids[$id] = true;
        }

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $sections
     * @param  list<mixed>  $files
     * @param  list<mixed>  $placements
     *
     * @phpstan-assert list<PlacementRow> $placements
     */
    private function assertPublishedRevisions(array $sections, array $files, array $placements): void
    {
        $documents = $this->sourceIds($this->rows($sections['documents']), 'documentId');
        $handles = [];
        foreach ($this->rows($sections['documents']) as $row) {
            if (is_array($row) && is_string($row['documentId'] ?? null) && is_string($row['handle'] ?? null)) {
                $handles[$row['handle']] = $row['documentId'];
            }
        }
        $assets = $this->sourceIds($files, 'fileId');
        $this->sourceIds($placements, 'placementId');
        $this->sourceIds($this->rows($sections['forms']), 'id');
        foreach ($placements as $placement) {
            if (! is_array($placement) || ! is_string($placement['fileId'] ?? null) || ! isset($assets[$placement['fileId']])
                || ! is_string($placement['ownerId'] ?? null) || ! isset($documents[$placement['ownerId']])) {
                throw new BundleException('invalid_id_map', 422, 'Missing placement owner or file.');
            }
        }

        // V2 re-seals every revision in input order. Never promote an unpublished or ambiguous revision.
        // A manifest names a document by the key its editor used: a handle or a UUID.
        $published = [];
        foreach ($sections['releases']['activeManifest']['documents'] ?? [] as $nodeId => $locales) {
            $nodeIdStr = (string) $nodeId;
            $lowerNodeId = strtolower($nodeIdStr);
            $id = isset($documents[$lowerNodeId]) ? $lowerNodeId : ($handles[$nodeIdStr] ?? '');
            if ($id === '' || isset($published[$id])) {
                throw new BundleException('unverified_revisions', 422, 'The published document is missing or ambiguous.');
            }
            $published[$id] = $locales;
        }
        $latest = [];
        foreach ($this->rows($sections['revisions']) as $row) {
            if (! is_array($row) || ! is_string($row['documentId'] ?? null) || ! isset($documents[$row['documentId']])
                || ! is_string($row['locale'] ?? null) || ! is_array($row['document'] ?? null)
                || ($row['revision'] ?? null) !== ($latest[$row['documentId']][$row['locale']] ?? 0) + 1) {
                throw new BundleException('unverified_revisions', 422, 'Invalid revision sequence.');
            }
            foreach (['documentId', 'locale', 'schemaVersion', 'format'] as $field) {
                if (! isset($row[$field]) || ($row['document'][$field] ?? null) !== $row[$field]) {
                    throw new BundleException('unverified_revisions', 422, 'Revision does not match the document envelope.');
                }
            }
            foreach ($this->rows($row['references'] ?? null) as $ref) {
                if (! is_array($ref) || ! is_string($ref['target'] ?? null) || ! is_string($ref['kind'] ?? null)) {
                    throw new BundleException('invalid_id_map', 422, 'Invalid reference.');
                }
                $lowerTarget = strtolower($ref['target']);
                if ($ref['kind'] === 'file' && ! isset($assets[$lowerTarget])) {
                    throw new BundleException('missing_remapped_file', 422, 'The referenced file is missing from this archive.');
                }
                if (in_array($ref['kind'], ['node', 'document', 'page', 'section'], true)
                    && ! isset($documents[$lowerTarget]) && ! isset($handles[$ref['target']])) {
                    throw new BundleException('invalid_id_map', 422, 'The referenced document is missing from this archive.');
                }
            }
            $latest[$row['documentId']][$row['locale']] = $row['revision'];
        }
        if (BundleManifestV2::canonicalJson($published) !== BundleManifestV2::canonicalJson($latest)) {
            throw new BundleException('unverified_revisions', 422, 'V2 requires the published UUID map to match every latest revision.');
        }
    }

    /** @return list<mixed> */
    private function rows(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    /**
     * @param  list<mixed>  $bpList
     * @return Generator<int, string>
     */
    private function importBlueprints(ExecutionContext $ctx, array $bpList): Generator
    {
        $seen = [];
        foreach ($bpList as $bp) {
            if (! is_array($bp) || ! is_string($bp['handle'] ?? null) || ! is_array($bp['definition'] ?? null)) {
                continue;
            }
            $handle = $bp['handle'];
            if (isset($seen[$handle])) {
                continue;
            }
            $seen[$handle] = true;

            $def = $bp['definition'];
            $fields = [];
            $rawFields = is_array($def['fields'] ?? null) ? $def['fields'] : [];
            foreach ($rawFields as $f) {
                if (! is_array($f) || ! is_string($f['id'] ?? null) || ! is_string($f['kind'] ?? null)) {
                    continue;
                }
                $fields[] = new Field(
                    id: $f['id'],
                    kind: $f['kind'],
                    column: is_string($f['column'] ?? null) ? $f['column'] : null,
                    columns: is_array($f['columns'] ?? null) ? array_values(array_map('strval', $f['columns'])) : [],
                    storageType: is_string($f['storageType'] ?? null) ? $f['storageType'] : null,
                    max: is_int($f['max'] ?? null) ? $f['max'] : null,
                    label: is_string($f['label'] ?? null) ? $f['label'] : $f['id'],
                    requiredOnCreate: (bool) ($f['requiredOnCreate'] ?? false),
                    nullable: (bool) ($f['nullable'] ?? true),
                    nullableDuringTransition: (bool) ($f['nullableDuringTransition'] ?? false),
                    exposeAs: is_string($f['exposeAs'] ?? null) ? $f['exposeAs'] : null,
                    collation: is_string($f['collation'] ?? null) ? $f['collation'] : null,
                    checkName: is_string($f['checkName'] ?? null) ? $f['checkName'] : null,
                    checkExpression: is_string($f['checkExpression'] ?? null) ? $f['checkExpression'] : null,
                    targetTable: is_string($f['targetTable'] ?? null) ? $f['targetTable'] : null,
                    childTable: is_string($f['childTable'] ?? null) ? $f['childTable'] : null,
                    unit: is_string($f['unit'] ?? null) ? $f['unit'] : null,
                    rangeMin: is_int($f['rangeMin'] ?? null) ? $f['rangeMin'] : null,
                    rangeMax: is_int($f['rangeMax'] ?? null) ? $f['rangeMax'] : null,
                    sinceVersion: is_int($f['sinceVersion'] ?? null) ? $f['sinceVersion'] : 1,
                    localized: (bool) ($f['localized'] ?? true),
                    meta: is_array($f['meta'] ?? null) ? $this->stringKeyMap($f['meta']) : [],
                );
            }

            $prefix = is_string($def['tablePrefix'] ?? null) ? $def['tablePrefix'] : 'ct';
            $primaryTable = is_string($def['primaryTable'] ?? null) ? $def['primaryTable'] : 'ct_'.$handle;
            $type = new TypeDefinition(
                typeKey: is_string($def['typeKey'] ?? null) ? $def['typeKey'] : "cms.{$handle}",
                package: is_string($def['package'] ?? null) ? $def['package'] : 'flexcms/bundle',
                tablePrefix: $prefix,
                primaryTable: $primaryTable,
                schemaVersion: is_int($def['schemaVersion'] ?? null) ? $def['schemaVersion'] : 1,
                fields: $fields,
                tables: is_array($def['tables'] ?? null) ? array_values(array_map('strval', $def['tables'])) : [$primaryTable],
                indexes: is_array($def['indexes'] ?? null) ? array_values($def['indexes']) : [],
                constraints: is_array($def['constraints'] ?? null) ? array_values($def['constraints']) : [],
                views: is_array($def['views'] ?? null) ? array_values($def['views']) : [],
            );

            $plan = $this->compileType->handle($type);
            $storageMode = is_string($bp['storageMode'] ?? null) ? $bp['storageMode'] : 'physical';
            $this->blueprints->upsert($ctx, $handle, $type, $plan->lock, $storageMode);
            yield $handle;
        }
    }

    /**
     * @param  list<mixed>  $mediaFiles
     * @param  array<string, string>  $blobPaths
     * @return Generator<int, string>
     */
    private function importMediaFiles(
        ExecutionContext $ctx,
        string $jobId,
        Principal $actor,
        array $mediaFiles,
        array $blobPaths,
        IdRemapper $remapper,
    ): Generator {
        foreach ($mediaFiles as $meta) {
            if (! is_array($meta) || ! is_string($meta['fileId'] ?? null)) {
                continue;
            }
            $oldFileId = strtolower($meta['fileId']);

            $bytes = file_get_contents($blobPaths[$oldFileId]);
            if (! is_string($bytes)) {
                throw new BundleException('blob_missing', 422, "Failed reading staged media blob '{$oldFileId}'.");
            }
            // A V2 archive proves neither current permission nor the absence of a revocation.
            $tags = is_array($meta['tags'] ?? null) ? array_values(array_map('strval', $meta['tags'])) : [];
            $upload = new AssetUpload(
                requestKey: "bundle-{$jobId}-{$oldFileId}",
                originalName: is_string($meta['originalName'] ?? null) ? $meta['originalName'] : "{$oldFileId}.bin",
                bytes: $bytes,
                declaredMimeType: is_string($meta['mimeType'] ?? null) ? $meta['mimeType'] : null,
                kind: is_string($meta['kind'] ?? null) ? $meta['kind'] : 'attachment',
                visibility: AssetVisibility::Private,
                altDefault: is_string($meta['altDefault'] ?? null) ? $meta['altDefault'] : '',
                title: is_string($meta['title'] ?? null) ? $meta['title'] : '',
                focalX: is_numeric($meta['focalX'] ?? null) ? (float) $meta['focalX'] : 0.5,
                focalY: is_numeric($meta['focalY'] ?? null) ? (float) $meta['focalY'] : 0.5,
                uploadedBy: $actor->principalId(),
                tagSlugs: $tags,
            );

            $record = $this->assets->upload($ctx, $upload);
            // DAM can return an earlier receipt for this request key. Visibility is not part of that key.
            $this->assertPrivateCopy($ctx, $record, $meta);
            unset($bytes);
            $remapper->registerExplicit('file', $oldFileId, $record->id);
            yield $oldFileId;
        }

        $remapper->assertNoSourceCollisions('document');
        $remapper->assertNoSourceCollisions('file');
        $remapper->assertNoSourceCollisions('form');
    }

    /** @param list<mixed> $files */
    private function lockPrivateCopies(ExecutionContext $ctx, IdRemapper $ids, array $files): void
    {
        if ($files === []) {
            return;
        }
        try {
            $this->assets->lockForUse($ctx, array_values($ids->all('file')), $this->jobs->db());
        } catch (MediaNotFoundException $error) {
            throw new BundleException('unsafe_imported_file', 409, previous: $error);
        }
        foreach ($files as $meta) {
            if (! is_array($meta) || ! is_string($meta['fileId'] ?? null)) {
                throw new BundleException('invalid_id_map');
            }
            $id = $ids->remapReferenceTarget('file', $meta['fileId']);
            $this->assertPrivateCopy($ctx, $this->assets->find($ctx, $id), $meta);
        }
    }

    /** @param array<array-key, mixed> $meta */
    private function assertPrivateCopy(ExecutionContext $ctx, ?AssetRecord $record, array $meta): void
    {
        $kind = is_string($meta['kind'] ?? null) ? $meta['kind'] : 'attachment';
        if (! $record instanceof AssetRecord || $record->visibility !== AssetVisibility::Private || $record->status !== AssetStatus::Active
            || $record->deletedAt instanceof DateTimeImmutable || $record->revokedAt instanceof DateTimeImmutable || $record->blobId === null
            || $record->sha256 !== $meta['sha256'] || $record->sizeBytes !== $meta['sizeBytes'] || $record->version !== 1
            || $record->installationId !== $ctx->installationId || $record->scopeType !== $ctx->scope->scopeType
            || $record->scopeId !== $ctx->scope->scopeId || $record->kind !== $kind
            || $this->assets->isRevoked($ctx, $record->id) || ! $this->assets->blobExists($record->blobId)) {
            throw new BundleException('unsafe_imported_file', 409, 'The imported file is not an active private copy.');
        }
    }

    /**
     * @param  list<mixed>  $docList
     * @return Generator<int, string>
     */
    private function importDocuments(ExecutionContext $ctx, array $docList, IdRemapper $remapper): Generator
    {
        foreach ($docList as $doc) {
            if (! is_array($doc) || ! is_string($doc['documentId'] ?? null)) {
                continue;
            }
            $oldDocId = strtolower($doc['documentId']);

            $newDocId = $remapper->map('document', $oldDocId);
            $kind = NodeKind::from(is_string($doc['kind'] ?? null) ? $doc['kind'] : 'page');
            if (is_string($doc['handle'] ?? null) && $remapper->has('document', $doc['handle'])) {
                $handle = $remapper->remapReferenceTarget('document', $doc['handle']);
            } elseif (is_string($doc['handle'] ?? null)) {
                $remapper->preserveHandle($doc['handle']);
                $handle = $doc['handle'];
            } else {
                $handle = $newDocId;
            }
            $parentId = is_string($doc['parentId'] ?? null) ? $remapper->remapReferenceTarget('document', $doc['parentId']) : null;
            $blueprintKey = is_string($doc['blueprintKey'] ?? null) ? $doc['blueprintKey'] : null;
            $sortOrder = is_int($doc['sortOrder'] ?? null) ? $doc['sortOrder'] : 0;

            $variants = is_array($doc['variants'] ?? null) ? $doc['variants'] : [];
            $first = true;
            foreach ($variants as $v) {
                if (! is_array($v)) {
                    continue;
                }
                $locale = is_string($v['locale'] ?? null) ? $v['locale'] : $ctx->locale;
                $slug = is_string($v['slug'] ?? null) ? $v['slug'] : $handle;
                $title = is_string($v['title'] ?? null) ? $v['title'] : $handle;
                $seoMeta = is_array($v['seoMeta'] ?? null) ? $this->stringKeyMap($v['seoMeta']) : [];
                $customAttrs = is_array($v['customAttrs'] ?? null) ? $this->stringKeyMap($v['customAttrs']) : [];
                $status = is_string($v['status'] ?? null) ? $v['status'] : 'draft';

                if ($first) {
                    $this->documents->create($ctx, new NewDocument(
                        handle: $handle,
                        kind: $kind,
                        locale: $locale,
                        slug: $slug,
                        title: $title,
                        blueprintKey: $blueprintKey,
                        parentId: $parentId,
                        seoMeta: $seoMeta,
                        customAttrs: $customAttrs,
                        documentId: $newDocId,
                        sortOrder: $sortOrder,
                        status: $status,
                    ));
                    $first = false;
                } else {
                    $this->documents->updateVariant($ctx, $newDocId, new DocumentVariantUpdate(
                        locale: $locale,
                        slug: $slug,
                        title: $title,
                        seoMeta: $seoMeta,
                        customAttrs: $customAttrs,
                        status: $status,
                    ));
                }
            }

            if ($first) {
                $this->documents->create($ctx, new NewDocument(
                    handle: $handle,
                    kind: $kind,
                    locale: $ctx->locale,
                    slug: $handle,
                    title: $handle,
                    blueprintKey: $blueprintKey,
                    parentId: $parentId,
                    documentId: $newDocId,
                    sortOrder: $sortOrder,
                ));
            }

            yield $oldDocId;
        }
    }

    /**
     * Imports sealed revisions in ascending order and verifies the persisted
     * `cms_references` multiset matches the remapped source multiset BEFORE any Release.
     *
     * @param  list<mixed>  $revList
     * @return Generator<int, string>
     */
    private function importRevisionsAndVerifyReferences(
        ExecutionContext $ctx,
        string $jobId,
        Principal $actor,
        array $revList,
        ImportProgress $progress,
    ): Generator {
        $remapper = $progress->ids;
        /** @var array<string, array<string, int>> $latest */
        $latest = [];

        foreach ($revList as $rev) {
            if (! is_array($rev) || ! is_string($rev['documentId'] ?? null)) {
                continue;
            }
            $oldDocId = strtolower($rev['documentId']);
            $locale = is_string($rev['locale'] ?? null) ? $rev['locale'] : $ctx->locale;
            $oldRevNo = is_int($rev['revision'] ?? null) ? $rev['revision'] : 1;
            $newDocId = $remapper->lookup('document', $oldDocId) ?? throw new BundleException('unverified_revisions', 422, 'Missing document mapping.');
            $extKey = "{$oldDocId}:{$locale}:r{$oldRevNo}";

            $rawDoc = is_array($rev['document'] ?? null) ? $this->stringKeyMap($rev['document']) : [];
            $remappedDoc = $remapper->remapDocumentPayload($rawDoc, $newDocId, $ctx->scope->scopeId);

            $persistedSet = $this->importRevision->handle(
                $ctx,
                $actor,
                $oldRevNo,
                ['locale' => $locale] + $remappedDoc,
                is_string($rev['source'] ?? null) ? $rev['source'] : 'site_bundle_v2',
                $newDocId,
            );

            // Verify exact cms_references multiset parity against remapped source references!
            $rawRefs = is_array($rev['references'] ?? null) ? $rev['references'] : [];
            $expectedEntries = [];
            $newSourceKey = "{$newDocId}/r{$oldRevNo}";
            foreach ($rawRefs as $idx => $entry) {
                if (! is_array($entry) || ! is_string($entry['kind'] ?? null) || ! is_string($entry['target'] ?? null)) {
                    continue;
                }
                $location = is_array($entry['location'] ?? null) ? $this->stringKeyMap($entry['location']) : [];
                if (is_string($location['section'] ?? null) && $location['section'] !== '') {
                    $location['section'] = $remapper->remapReferenceTarget('document', $location['section']);
                }
                $expectedEntries[] = new ReferenceEntry(
                    sourceKey: $newSourceKey,
                    location: $location,
                    fieldId: is_string($entry['fieldId'] ?? null) ? $entry['fieldId'] : '',
                    kind: $entry['kind'],
                    target: $remapper->remapReferenceTarget($entry['kind'], $entry['target']),
                    ordinal: is_int($entry['ordinal'] ?? null) ? $entry['ordinal'] : (((int) $idx) + 1),
                );
            }
            $expectedSet = new ReferenceSet($expectedEntries);
            if (! $this->referenceMultisetsEqual($expectedSet, $persistedSet)) {
                $diff = $expectedSet->diffMultiset($persistedSet);
                throw new BundleException(
                    'reference_multiset_mismatch',
                    422,
                    "Reference multiset mismatch for imported document '{$newDocId}/{$locale}#{$oldRevNo}'.",
                    $diff,
                );
            }

            $latest[$newDocId][$locale] = $oldRevNo;

            yield $extKey;
        }

        $progress->latestRevisions = $latest;
    }

    /**
     * @param  list<PlacementRow>  $placementList
     * @return Generator<int, string>
     */
    private function importPlacements(ExecutionContext $ctx, array $placementList, IdRemapper $remapper): Generator
    {
        foreach ($placementList as $p) {
            $oldPlacementId = $p['placementId'];
            $oldFileId = $p['fileId'];
            $newFileId = $remapper->lookup('file', $oldFileId);
            if ($newFileId === null) {
                throw new BundleException('missing_remapped_file', 422, "Placement references unknown source file '{$oldFileId}'.");
            }
            $newOwnerId = $remapper->remapReferenceTarget('document', $p['ownerId']);

            $newPlacementId = $this->placements->recordPlacement(
                ctx: $ctx,
                fileId: $newFileId,
                fileVersion: is_int($p['fileVersion'] ?? null) ? $p['fileVersion'] : 1,
                ownerKind: is_string($p['ownerKind'] ?? null) ? $p['ownerKind'] : 'cms.page',
                ownerId: $newOwnerId,
                slotKey: is_string($p['slotKey'] ?? null) ? $p['slotKey'] : 'default',
                visibility: AssetVisibility::Private,
            );

            $remapper->registerExplicit('placement', $oldPlacementId, $newPlacementId);
            yield "placement:{$oldPlacementId}";
        }
    }

    /**
     * @param  list<mixed>  $formList
     * @return Generator<int, string>
     */
    private function importForms(ExecutionContext $ctx, array $formList, IdRemapper $remapper): Generator
    {
        foreach ($formList as $f) {
            if (! is_array($f) || ! is_string($f['handle'] ?? null) || ! is_string($f['id'] ?? null)) {
                continue;
            }
            $oldId = strtolower($f['id']);

            $newId = $remapper->map('form', $oldId);
            $this->forms->createForm($ctx, new NewForm(
                handle: $f['handle'],
                title: is_string($f['title'] ?? null) ? $f['title'] : $f['handle'],
                schemaJson: is_array($f['schemaJson'] ?? null) ? $this->stringKeyMap($f['schemaJson']) : [],
                retentionDays: is_int($f['retentionDays'] ?? null) ? $f['retentionDays'] : 90,
                notifyConfig: is_array($f['notifyConfig'] ?? null) ? $this->stringKeyMap($f['notifyConfig']) : [],
                webhookEvent: is_string($f['webhookEvent'] ?? null) ? $f['webhookEvent'] : null,
                isActive: (bool) ($f['isActive'] ?? true),
                id: $newId,
            ));
            yield $oldId;
        }
    }

    /**
     * @param  list<mixed>  $redirectList
     * @return Generator<int, string>
     */
    private function importRedirects(ExecutionContext $ctx, array $redirectList): Generator
    {
        foreach ($redirectList as $r) {
            if (! is_array($r) || ! is_string($r['sourcePath'] ?? null)) {
                continue;
            }
            $locale = is_string($r['locale'] ?? null) ? $r['locale'] : $ctx->locale;
            $sourcePath = $r['sourcePath'];
            $targetPath = is_string($r['targetPath'] ?? null) ? $r['targetPath'] : '';
            $statusCode = is_int($r['statusCode'] ?? null) ? $r['statusCode'] : 301;
            $active = (bool) ($r['active'] ?? true);

            $this->redirects->upsert($ctx, $sourcePath, $targetPath, $statusCode, $active, $locale);
            yield "{$locale}:{$sourcePath}";
        }
    }

    /**
     * @param  list<mixed>  $settingsList
     * @return Generator<int, string>
     */
    private function importSettings(ExecutionContext $ctx, array $settingsList): Generator
    {
        foreach ($settingsList as $s) {
            if (! is_array($s) || ! is_string($s['namespace'] ?? null) || ! is_string($s['settingKey'] ?? null)) {
                continue;
            }
            $ns = $s['namespace'];
            $key = $s['settingKey'];
            $this->settings->put(
                scope: SettingsScope::site($ctx->tenantId, $ctx->scope->scopeId),
                namespace: $ns,
                settingKey: $key,
                value: $s['value'] ?? null,
                isSecret: false,
                publicSafe: (bool) ($s['publicSafe'] ?? false),
                autoload: (bool) ($s['autoload'] ?? false),
            );
            yield "{$ns}.{$key}";
        }
    }

    /**
     * Publishes initial `release_no = 1` strictly via public `ReleaseRepository` contract
     * so `InternalEncapsulationArchTest` stays clean.
     *
     * @param  array<string, mixed>  $releaseSection
     * @param  list<mixed>  $compiledRoutes
     * @param  array<string, array<string, int>>  $latestRevisions
     */
    private function publishInitialRelease(
        ExecutionContext $ctx,
        Principal $actor,
        string $jobId,
        array $releaseSection,
        array $compiledRoutes,
        array $latestRevisions,
        IdRemapper $remapper,
    ): ?int {
        if ($latestRevisions === [] && $compiledRoutes === []) {
            return null;
        }

        $activeRaw = is_array($releaseSection['activeManifest'] ?? null) ? $releaseSection['activeManifest'] : [];
        $releaseTag = is_string($activeRaw['release'] ?? null) && $activeRaw['release'] !== '' ? $activeRaw['release'] : 'b1';
        $theme = is_string($activeRaw['theme'] ?? null) && $activeRaw['theme'] !== '' ? $activeRaw['theme'] : 'agency';
        $canonicalDomain = is_string($activeRaw['canonicalDomain'] ?? null) ? $activeRaw['canonicalDomain'] : '';

        $docMap = [];
        foreach ($activeRaw['documents'] ?? [] as $nodeId => $locales) {
            $docMap[$remapper->remapReferenceTarget('document', (string) $nodeId)] = $locales;
        }

        $routeEntries = [];
        $externalPathToLocale = [];
        $sitemap = [];
        foreach ($compiledRoutes as $row) {
            if (! is_array($row) || ! is_string($row['normalized_path'] ?? null) || ! is_string($row['locale'] ?? null)) {
                continue;
            }
            $rawTarget = is_string($row['target'] ?? null) ? $row['target'] : '';
            $remappedTarget = $remapper->remapReferenceTarget('document', $rawTarget);
            if (! isset($docMap[$remappedTarget][$row['locale']])) {
                throw new BundleException('unverified_revisions', 422, 'Route has no published target.');
            }
            $kind = is_string($row['kind'] ?? null) ? $row['kind'] : 'canonical';
            $indexable = (bool) ($row['indexable'] ?? false);
            $owner = is_string($row['owner'] ?? null) ? $row['owner'] : 'cms.content';
            $path = $row['normalized_path'];
            $locale = $row['locale'];

            $routeEntries[] = new RouteEntry(
                siteId: $ctx->scope->scopeId,
                locale: $locale,
                normalizedPath: $path,
                owner: $owner,
                target: $remappedTarget,
                kind: $kind,
                indexable: $indexable,
                releaseNo: 1,
            );
            $externalPathToLocale[$path] = $locale;
            if ($kind === 'canonical' && $indexable) {
                $sitemap[] = [
                    'path' => $path,
                    'canonicalUrl' => ($canonicalDomain !== '' ? "https://{$canonicalDomain}" : '').$path,
                    'locale' => $locale,
                    'owner' => $owner,
                    'target' => $remappedTarget,
                ];
            }
        }

        $routesHash = hash('sha256', BundleManifestV2::canonicalJson(array_map(
            static fn (RouteEntry $e): array => $e->toArray(),
            $routeEntries,
        )));

        $domainAliases = is_array($activeRaw['domainAliases'] ?? null)
            ? array_values(array_filter($activeRaw['domainAliases'], 'is_string'))
            : [];
        $reservedSubtrees = is_array($activeRaw['reservedSubtrees'] ?? null)
            ? array_values(array_filter($activeRaw['reservedSubtrees'], 'is_string'))
            : [];
        $supportedLocales = is_array($activeRaw['supportedLocales'] ?? null) && $activeRaw['supportedLocales'] !== []
            ? array_values(array_filter($activeRaw['supportedLocales'], 'is_string'))
            : ['ru', 'en'];
        /** @var array<string, array<string, mixed>> $lockedValues */
        $lockedValues = is_array($activeRaw['lockedValues'] ?? null) ? $this->stringKeyMap($activeRaw['lockedValues']) : [];
        /** @var array<string, array<string, mixed>> $themeDefaults */
        $themeDefaults = is_array($activeRaw['themeDefaults'] ?? null) ? $this->stringKeyMap($activeRaw['themeDefaults']) : [];
        $assets = is_array($activeRaw['assets'] ?? null) ? $this->stringKeyMap($activeRaw['assets']) : [];
        // Never carry a source installation's block registry checksum across installations.
        unset($assets['registryChecksum']);

        $routeMap = new RouteMap(
            entries: $routeEntries,
            externalPathToLocale: $externalPathToLocale,
            canonicalDomain: $canonicalDomain,
            domainAliases: $domainAliases,
            reservedSubtrees: $reservedSubtrees,
            sitemap: $sitemap,
            routesHash: $routesHash,
        );

        $manifest = Manifest::create(
            installationId: $ctx->installationId,
            siteId: $ctx->scope->scopeId,
            locale: $ctx->locale,
            releaseNo: 1,
            baseReleaseNo: null,
            release: $releaseTag,
            theme: $theme,
            documents: $docMap,
            routes: $routeEntries,
            placements: [],
            assets: $assets,
            lockedValues: $lockedValues,
            themeDefaults: $themeDefaults,
            reservedSubtrees: $reservedSubtrees,
            domainAliases: $domainAliases,
            canonicalDomain: $canonicalDomain,
            supportedLocales: $supportedLocales,
        );

        $conn = $this->releases->db();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $conn->transaction(function () use ($ctx, $actor, $jobId, $manifest, $routeMap, $conn, $now): void {
            $opKey = "bundle-import-{$jobId}-r1";
            $inputHash = hash('sha256', "bundle-import\n{$jobId}\n{$manifest->manifestHash}");
            $eventId = (string) Str::uuid7();

            $this->releases->insertRelease(
                scope: $ctx,
                manifest: $manifest,
                operationKey: $opKey,
                inputHash: $inputHash,
                subjectId: $actor->principalId(),
                impactHash: $manifest->manifestHash,
                eventId: $eventId,
                createdAt: $now,
            );
            $this->releases->insertRoutes($ctx, 1, $routeMap);
            $conn->statement('SET CONSTRAINTS ALL IMMEDIATE');

            if (! $this->releases->advance($ctx, new ExpectedHead(null), $manifest)) {
                throw new BundleException('release_head_cas_failed', 409, 'Failed to advance pub_release_heads for imported bundle.');
            }
            if ($this->outbox instanceof EventOutbox) {
                $this->outbox->publish(
                    $conn,
                    $ctx,
                    new PublicationReleased(null, $manifest->releaseNo, $manifest->manifestHash, $ctx->restoreEpoch),
                    eventId: $eventId,
                    stream: "pub:{$ctx->scope->scopeId}",
                    revision: $manifest->releaseNo,
                );
            }
        });

        return 1;
    }

    /**
     * Compares two ReferenceSets as exact multisets using canonical key-sorted JSON for `location`
     * so PostgreSQL JSONB key ordering never triggers false mismatches.
     */
    private function referenceMultisetsEqual(ReferenceSet $expected, ReferenceSet $actual): bool
    {
        $left = [];
        foreach ($expected->entries as $entry) {
            $tuple = implode("\x1f", [
                $entry->kind,
                $entry->target,
                BundleManifestV2::canonicalJson($entry->location),
                $entry->fieldId,
            ]);
            $left[$tuple] = ($left[$tuple] ?? 0) + 1;
        }
        $right = [];
        foreach ($actual->entries as $entry) {
            $tuple = implode("\x1f", [
                $entry->kind,
                $entry->target,
                BundleManifestV2::canonicalJson($entry->location),
                $entry->fieldId,
            ]);
            $right[$tuple] = ($right[$tuple] ?? 0) + 1;
        }
        ksort($left, SORT_STRING);
        ksort($right, SORT_STRING);

        return $left === $right;
    }

    /** @return array<string, mixed> */
    private function stringKeyMap(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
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
}
