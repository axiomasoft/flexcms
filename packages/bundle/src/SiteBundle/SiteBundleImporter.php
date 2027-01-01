<?php

declare(strict_types=1);

namespace Flex\Bundle\SiteBundle;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Bundle\Exceptions\BundleException;
use Flex\Bundle\Persistence\BundleJobRepository;
use Flex\Content\Blueprints\BlueprintRepository;
use Flex\Content\Blueprints\Compiler\CompileType;
use Flex\Content\Blueprints\Field;
use Flex\Content\Blueprints\TypeDefinition;
use Flex\Content\Documents\DocumentManager;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\ReferenceEntry;
use Flex\Content\Documents\ReferenceSet;
use Flex\Content\Editing\DocumentDraftPatch;
use Flex\Content\Editing\RevisionRequest;
use Flex\Content\SaveDraft;
use Flex\Content\SealRevision;
use Flex\Dam\Contracts\AssetManager;
use Flex\Dam\Data\AssetUpload;
use Flex\Dam\Enums\AssetVisibility;
use Flex\Forms\FormsRepository;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Settings\CascadeSettingsStore;
use Flex\Media\Usage\PlacementRepository;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\ExpectedHead;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\RouteEntry;
use Flex\Publication\Data\RouteMap;
use Flex\Publication\Redirects\RedirectRepository;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Graph importer for `SiteBundle` v2.0 archives.
 * Enforces archive size limits and SHA-256 verification of all sections and streamed blobs
 * before any write, persists the remapped UUIDv7 map and completed sections in `bnd_jobs`
 * for atomic per-section execution and restartability, verifies exact `cms_references`
 * multiset parity before creating the first Release, and records progress in `bnd_cursors`.
 */
final readonly class SiteBundleImporter
{
    public const int DEFAULT_MAX_UNPACKED_BYTES = 268_435_456;

    public const int DEFAULT_MAX_BLOB_BYTES = 67_108_864;

    public const int DEFAULT_MAX_SECTION_BYTES = 33_554_432;

    private const int STREAM_CHUNK_BYTES = 65_536;

    public function __construct(
        private BundleJobRepository $jobs,
        private BlueprintRepository $blueprints,
        private CompileType $compileType,
        private DocumentManager $documents,
        private SaveDraft $saveDraft,
        private SealRevision $sealRevision,
        private AssetManager $assets,
        private PlacementRepository $placements,
        private ReleaseRepository $releases,
        private RedirectRepository $redirects,
        private FormsRepository $forms,
        private CascadeSettingsStore $settings,
        private int $maxUnpackedBytes = self::DEFAULT_MAX_UNPACKED_BYTES,
        private int $maxBlobBytes = self::DEFAULT_MAX_BLOB_BYTES,
        private int $maxSectionBytes = self::DEFAULT_MAX_SECTION_BYTES,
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
    ): SiteBundleImportReport {
        $tempDir = rtrim(sys_get_temp_dir(), '/').'/flexcms_bundle_import_'.bin2hex(random_bytes(8));
        try {
            [$manifest, $sections, , $blobPaths] = $this->readAndVerifyArchive($archivePath, $tempDir);

            return $this->runImport(
                ctx: $ctx,
                actor: $actor,
                manifest: $manifest,
                sections: $sections,
                blobs: [],
                blobPaths: $blobPaths,
                jobId: $jobId,
                rawVerified: true,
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
            $rawManifest = $this->readZipEntryBounded($zip, 'manifest.json', $this->maxSectionBytes, $totalReadBytes);
            $manifestArr = json_decode($rawManifest, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($manifestArr)) {
                throw new BundleException('manifest_invalid', 422, 'manifest.json must decode to an object.');
            }
            $manifest = BundleManifestV2::fromArray($this->stringKeyMap($manifestArr));

            $sections = [];
            foreach (BundleManifestV2::SECTIONS as $section) {
                $rawSection = $this->readZipEntryBounded($zip, "{$section}/data.json", $this->maxSectionBytes, $totalReadBytes);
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
                if ($rawSize > $this->maxSectionBytes) {
                    throw new BundleException(
                        'archive_size_limit_exceeded',
                        413,
                        "Archive entry '{$name}' exceeds maxSectionBytes limit ({$rawSize} > {$this->maxSectionBytes}).",
                        ['entry' => $name, 'declaredBytes' => $rawSize, 'maxSectionBytes' => $this->maxSectionBytes],
                    );
                }
            } elseif (str_starts_with($name, 'media/blobs/') && $rawSize > $this->maxBlobBytes) {
                throw new BundleException(
                    'archive_size_limit_exceeded',
                    413,
                    "Archive blob '{$name}' exceeds maxBlobBytes limit ({$rawSize} > {$this->maxBlobBytes}).",
                    ['entry' => $name, 'declaredBytes' => $rawSize, 'maxBlobBytes' => $this->maxBlobBytes],
                );
            }

            $totalDeclaredBytes += $rawSize;
            if ($totalDeclaredBytes > $this->maxUnpackedBytes) {
                throw new BundleException(
                    'archive_size_limit_exceeded',
                    413,
                    "Archive unpacked size exceeds maxUnpackedBytes limit ({$totalDeclaredBytes} > {$this->maxUnpackedBytes}).",
                    ['declaredBytes' => $totalDeclaredBytes, 'maxUnpackedBytes' => $this->maxUnpackedBytes],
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
            if ($sizeBytes > $this->maxBlobBytes) {
                throw new BundleException(
                    'archive_size_limit_exceeded',
                    413,
                    "Declared media blob '{$fileId}' exceeds maxBlobBytes limit ({$sizeBytes} > {$this->maxBlobBytes}).",
                    ['fileId' => $fileId, 'declaredBytes' => $sizeBytes, 'maxBlobBytes' => $this->maxBlobBytes],
                );
            }
            $totalDeclared += $sizeBytes;
            if ($totalDeclared > $this->maxUnpackedBytes) {
                throw new BundleException(
                    'archive_size_limit_exceeded',
                    413,
                    "Declared media payload exceeds maxUnpackedBytes limit ({$totalDeclared} > {$this->maxUnpackedBytes}).",
                    ['declaredBytes' => $totalDeclared, 'maxUnpackedBytes' => $this->maxUnpackedBytes],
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
                if ($totalReadBytes > $this->maxUnpackedBytes) {
                    throw new BundleException(
                        'archive_size_limit_exceeded',
                        413,
                        "Archive unpacked size exceeds maxUnpackedBytes limit ({$totalReadBytes} > {$this->maxUnpackedBytes}).",
                        ['maxUnpackedBytes' => $this->maxUnpackedBytes],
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
                if ($entryBytes > $this->maxBlobBytes) {
                    throw new BundleException(
                        'archive_size_limit_exceeded',
                        413,
                        "Media blob '{$oldFileId}' exceeds maxBlobBytes limit ({$entryBytes} > {$this->maxBlobBytes}).",
                        ['fileId' => $oldFileId, 'maxBlobBytes' => $this->maxBlobBytes],
                    );
                }
                if ($totalReadBytes > $this->maxUnpackedBytes) {
                    throw new BundleException(
                        'archive_size_limit_exceeded',
                        413,
                        "Archive unpacked size exceeds maxUnpackedBytes limit ({$totalReadBytes} > {$this->maxUnpackedBytes}).",
                        ['maxUnpackedBytes' => $this->maxUnpackedBytes],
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
     * @param  array<string, mixed>  $sections
     * @param  array<string, string>  $blobs
     * @param  ?callable(string): void  $afterSection
     */
    public function import(
        ExecutionContext $ctx,
        Principal $actor,
        BundleManifestV2 $manifest,
        array $sections,
        array $blobs = [],
        ?string $jobId = null,
        bool $rawVerified = false,
        ?callable $afterSection = null,
    ): SiteBundleImportReport {
        return $this->runImport(
            ctx: $ctx,
            actor: $actor,
            manifest: $manifest,
            sections: $sections,
            blobs: $blobs,
            blobPaths: [],
            jobId: $jobId,
            rawVerified: $rawVerified,
            afterSection: $afterSection,
        );
    }

    /**
     * @param  array<string, mixed>  $sections
     * @param  array<string, string>  $blobs
     * @param  array<string, string>  $blobPaths
     * @param  ?callable(string): void  $afterSection
     */
    private function runImport(
        ExecutionContext $ctx,
        Principal $actor,
        BundleManifestV2 $manifest,
        array $sections,
        array $blobs,
        array $blobPaths,
        ?string $jobId,
        bool $rawVerified,
        ?callable $afterSection,
    ): SiteBundleImportReport {
        // 1. Fail-closed verification of ALL 8 sections & ALL media blobs BEFORE any DB write!
        foreach (BundleManifestV2::SECTIONS as $section) {
            if (! array_key_exists($section, $sections)) {
                throw new BundleException('section_missing', 422, "Missing section '{$section}'.");
            }
            if (! $rawVerified) {
                $manifest->verifySection($section, BundleManifestV2::canonicalJson($sections[$section]));
            }
        }

        $mediaSection = is_array($sections['media'] ?? null) ? $sections['media'] : [];
        $mediaFiles = is_array($mediaSection['files'] ?? null) ? $mediaSection['files'] : [];
        if ($blobPaths === []) {
            $totalBlobBytes = 0;
            foreach ($mediaFiles as $fileMeta) {
                if (! is_array($fileMeta) || ! is_string($fileMeta['fileId'] ?? null)) {
                    continue;
                }
                $oldFileId = strtolower($fileMeta['fileId']);
                $expectedSha = is_string($fileMeta['sha256'] ?? null) ? $fileMeta['sha256'] : '';
                if (! array_key_exists($oldFileId, $blobs)) {
                    throw new BundleException('blob_missing', 422, "Missing media blob '{$oldFileId}'.");
                }
                $blobLen = strlen($blobs[$oldFileId]);
                $totalBlobBytes += $blobLen;
                if ($blobLen > $this->maxBlobBytes) {
                    throw new BundleException(
                        'archive_size_limit_exceeded',
                        413,
                        "Media blob '{$oldFileId}' exceeds maxBlobBytes limit ({$blobLen} > {$this->maxBlobBytes}).",
                        ['fileId' => $oldFileId, 'maxBlobBytes' => $this->maxBlobBytes],
                    );
                }
                if ($totalBlobBytes > $this->maxUnpackedBytes) {
                    throw new BundleException(
                        'archive_size_limit_exceeded',
                        413,
                        "Archive unpacked size exceeds maxUnpackedBytes limit ({$totalBlobBytes} > {$this->maxUnpackedBytes}).",
                        ['maxUnpackedBytes' => $this->maxUnpackedBytes],
                    );
                }
                $actualSha = hash('sha256', $blobs[$oldFileId]);
                if ($expectedSha === '' || ! hash_equals($expectedSha, $actualSha)) {
                    throw new BundleException('blob_digest_mismatch', 422, "SHA-256 mismatch for media blob '{$oldFileId}'.");
                }
            }
        } else {
            foreach ($mediaFiles as $fileMeta) {
                if (! is_array($fileMeta) || ! is_string($fileMeta['fileId'] ?? null)) {
                    continue;
                }
                $oldFileId = strtolower($fileMeta['fileId']);
                if (! array_key_exists($oldFileId, $blobPaths) || ! is_file($blobPaths[$oldFileId])) {
                    throw new BundleException('blob_missing', 422, "Missing staged media blob '{$oldFileId}'.");
                }
            }
        }

        $job = $this->jobs->requireOrStartJob($ctx, 'import', $jobId, $manifest->bundleDigest);
        $jobCompleted = $job->status === 'completed';

        try {
            $checkpoint = $this->hydrateCheckpoint($job->report);
            $remapper = IdRemapper::fromArray($checkpoint['idMap']);
            $completedSections = $checkpoint['completedSections'];
            $latestRevisions = $checkpoint['latestRevisions'];

            // Pre-map all documents and forms so forward references resolve deterministically
            // and keep existing remapped IDs unchanged on restart.
            $docList = is_array($sections['documents'] ?? null) ? array_values($sections['documents']) : [];
            foreach ($docList as $doc) {
                if (is_array($doc) && is_string($doc['documentId'] ?? null)) {
                    $remapper->map('document', $doc['documentId']);
                }
            }
            $formList = is_array($sections['forms'] ?? null) ? array_values($sections['forms']) : [];
            foreach ($formList as $form) {
                if (is_array($form) && is_string($form['id'] ?? null)) {
                    $remapper->map('form', $form['id']);
                }
            }

            $checkpoint['idMap'] = $remapper->toArray();
            if (! $jobCompleted) {
                $this->jobs->saveCheckpoint($job->jobId, $checkpoint);
            }

            $conn = $this->jobs->db();
            $bpList = is_array($sections['blueprints'] ?? null) ? array_values($sections['blueprints']) : [];
            $revList = is_array($sections['revisions'] ?? null) ? array_values($sections['revisions']) : [];
            $placementList = is_array($mediaSection['placements'] ?? null) ? array_values($mediaSection['placements']) : [];
            $routesSection = is_array($sections['routes'] ?? null) ? $sections['routes'] : [];
            $redirectList = is_array($routesSection['redirects'] ?? null) ? array_values($routesSection['redirects']) : [];
            $settingsList = is_array($sections['settings'] ?? null) ? array_values($sections['settings']) : [];
            $releaseSection = is_array($sections['releases'] ?? null) ? $this->stringKeyMap($sections['releases']) : [];
            $compiledRoutes = is_array($routesSection['compiled'] ?? null) ? array_values($routesSection['compiled']) : [];

            $counts = [
                'blueprints' => $completedSections['blueprints']['count'] ?? 0,
                'media' => $completedSections['media']['count'] ?? 0,
                'documents' => $completedSections['documents']['count'] ?? 0,
                'revisions' => $completedSections['revisions']['count'] ?? 0,
                'placements' => $completedSections['placements']['count'] ?? 0,
                'forms' => $completedSections['forms']['count'] ?? 0,
                'routes' => $completedSections['routes']['count'] ?? 0,
                'settings' => $completedSections['settings']['count'] ?? 0,
            ];
            $releaseNo = $completedSections['releases']['releaseNo'] ?? null;

            // 2. Import Blueprints
            if (! isset($completedSections['blueprints'])) {
                $counts['blueprints'] = $conn->transaction(function () use ($ctx, $job, $bpList, &$checkpoint, &$completedSections): int {
                    $count = $this->importBlueprints($ctx, $job->jobId, $bpList);
                    $completedSections['blueprints'] = ['count' => $count];
                    $checkpoint['completedSections'] = $completedSections;
                    $this->jobs->saveCheckpoint($job->jobId, $checkpoint);

                    return $count;
                });
                if ($afterSection !== null) {
                    $afterSection('blueprints');
                }
            }

            // 3. Import Media Files (capturing AssetManager's generated UUIDv7)
            if (! isset($completedSections['media'])) {
                $counts['media'] = $conn->transaction(function () use ($ctx, $job, $actor, $mediaFiles, $blobs, $blobPaths, $remapper, &$checkpoint, &$completedSections): int {
                    $count = $this->importMediaFiles($ctx, $job->jobId, $actor, array_values($mediaFiles), $blobs, $blobPaths, $remapper);
                    $remapper->assertNoSourceCollisions('document');
                    $remapper->assertNoSourceCollisions('file');
                    $remapper->assertNoSourceCollisions('form');
                    $completedSections['media'] = ['count' => $count];
                    $checkpoint['idMap'] = $remapper->toArray();
                    $checkpoint['completedSections'] = $completedSections;
                    $this->jobs->saveCheckpoint($job->jobId, $checkpoint);

                    return $count;
                });
                if ($afterSection !== null) {
                    $afterSection('media');
                }
            }

            // 4. Import Documents & Variants (topological parent-first order)
            if (! isset($completedSections['documents'])) {
                $counts['documents'] = $conn->transaction(function () use ($ctx, $job, $docList, $remapper, &$checkpoint, &$completedSections): int {
                    $count = $this->importDocuments($ctx, $job->jobId, $docList, $remapper);
                    $completedSections['documents'] = ['count' => $count];
                    $checkpoint['idMap'] = $remapper->toArray();
                    $checkpoint['completedSections'] = $completedSections;
                    $this->jobs->saveCheckpoint($job->jobId, $checkpoint);

                    return $count;
                });
                if ($afterSection !== null) {
                    $afterSection('documents');
                }
            }

            // 5. Import Revisions & verify cms_references multiset BEFORE first Release!
            if (! isset($completedSections['revisions'])) {
                $counts['revisions'] = $conn->transaction(function () use ($ctx, $job, $actor, $revList, $remapper, &$latestRevisions, &$checkpoint, &$completedSections): int {
                    [$count, $importedLatest] = $this->importRevisionsAndVerifyReferences($ctx, $job->jobId, $actor, $revList, $remapper);
                    $latestRevisions = $importedLatest;
                    $completedSections['revisions'] = ['count' => $count];
                    $checkpoint['idMap'] = $remapper->toArray();
                    $checkpoint['latestRevisions'] = $latestRevisions;
                    $checkpoint['completedSections'] = $completedSections;
                    $this->jobs->saveCheckpoint($job->jobId, $checkpoint);

                    return $count;
                });
                if ($afterSection !== null) {
                    $afterSection('revisions');
                }
            }

            // 6. Rebuild cms_med_placements with remapped fileId and ownerId
            if (! isset($completedSections['placements'])) {
                $counts['placements'] = $conn->transaction(function () use ($ctx, $job, $placementList, $remapper, &$checkpoint, &$completedSections): int {
                    $count = $this->importPlacements($ctx, $job->jobId, $placementList, $remapper);
                    $completedSections['placements'] = ['count' => $count];
                    $checkpoint['idMap'] = $remapper->toArray();
                    $checkpoint['completedSections'] = $completedSections;
                    $this->jobs->saveCheckpoint($job->jobId, $checkpoint);

                    return $count;
                });
                if ($afterSection !== null) {
                    $afterSection('placements');
                }
            }

            // 7. Import Forms
            if (! isset($completedSections['forms'])) {
                $counts['forms'] = $conn->transaction(function () use ($ctx, $job, $formList, $remapper, &$checkpoint, &$completedSections): int {
                    $count = $this->importForms($ctx, $job->jobId, $formList, $remapper);
                    $completedSections['forms'] = ['count' => $count];
                    $checkpoint['idMap'] = $remapper->toArray();
                    $checkpoint['completedSections'] = $completedSections;
                    $this->jobs->saveCheckpoint($job->jobId, $checkpoint);

                    return $count;
                });
                if ($afterSection !== null) {
                    $afterSection('forms');
                }
            }

            // 8. Import Redirects
            if (! isset($completedSections['routes'])) {
                $counts['routes'] = $conn->transaction(function () use ($ctx, $job, $redirectList, &$checkpoint, &$completedSections): int {
                    $count = $this->importRedirects($ctx, $job->jobId, $redirectList);
                    $completedSections['routes'] = ['count' => $count];
                    $checkpoint['completedSections'] = $completedSections;
                    $this->jobs->saveCheckpoint($job->jobId, $checkpoint);

                    return $count;
                });
                if ($afterSection !== null) {
                    $afterSection('routes');
                }
            }

            // 9. Import non-secret site settings
            if (! isset($completedSections['settings'])) {
                $counts['settings'] = $conn->transaction(function () use ($ctx, $job, $settingsList, &$checkpoint, &$completedSections): int {
                    $count = $this->importSettings($ctx, $job->jobId, $settingsList);
                    $completedSections['settings'] = ['count' => $count];
                    $checkpoint['completedSections'] = $completedSections;
                    $this->jobs->saveCheckpoint($job->jobId, $checkpoint);

                    return $count;
                });
                if ($afterSection !== null) {
                    $afterSection('settings');
                }
            }

            // 10. Create initial Release (release_no = 1) ONLY AFTER reference multiset verification!
            if (! isset($completedSections['releases'])) {
                $releaseNo = $conn->transaction(function () use (
                    $ctx,
                    $actor,
                    $job,
                    $manifest,
                    $releaseSection,
                    $compiledRoutes,
                    $latestRevisions,
                    $remapper,
                    $counts,
                    &$checkpoint,
                    &$completedSections,
                ): ?int {
                    $publishedReleaseNo = $this->publishInitialRelease(
                        ctx: $ctx,
                        actor: $actor,
                        jobId: $job->jobId,
                        releaseSection: $releaseSection,
                        compiledRoutes: $compiledRoutes,
                        latestRevisions: $latestRevisions,
                        remapper: $remapper,
                    );
                    $this->jobs->recordCursor($job->jobId, 'releases', $publishedReleaseNo !== null ? "r{$publishedReleaseNo}" : 'none');

                    $completedSections['releases'] = [
                        'count' => $publishedReleaseNo !== null ? 1 : 0,
                        'releaseNo' => $publishedReleaseNo,
                    ];
                    $checkpoint['idMap'] = $remapper->toArray();
                    $checkpoint['latestRevisions'] = $latestRevisions;
                    $checkpoint['completedSections'] = $completedSections;

                    $this->jobs->markCompleted($job->jobId, [
                        'blueprints' => $counts['blueprints'],
                        'mediaFiles' => $counts['media'],
                        'documents' => $counts['documents'],
                        'revisions' => $counts['revisions'],
                        'placements' => $counts['placements'],
                        'forms' => $counts['forms'],
                        'redirects' => $counts['routes'],
                        'settings' => $counts['settings'],
                        'releaseNo' => $publishedReleaseNo,
                        'referenceMultisetVerified' => true,
                        'checkpoint' => $checkpoint,
                    ], $manifest->bundleDigest);

                    return $publishedReleaseNo;
                });
                $jobCompleted = true;
                if ($afterSection !== null) {
                    $afterSection('releases');
                }
            } elseif (! $jobCompleted) {
                $this->jobs->markCompleted($job->jobId, [
                    'blueprints' => $counts['blueprints'],
                    'mediaFiles' => $counts['media'],
                    'documents' => $counts['documents'],
                    'revisions' => $counts['revisions'],
                    'placements' => $counts['placements'],
                    'forms' => $counts['forms'],
                    'redirects' => $counts['routes'],
                    'settings' => $counts['settings'],
                    'releaseNo' => $releaseNo,
                    'referenceMultisetVerified' => true,
                    'checkpoint' => $checkpoint,
                ], $manifest->bundleDigest);
                $jobCompleted = true;
            }

            return new SiteBundleImportReport(
                jobId: $job->jobId,
                bundleDigest: $manifest->bundleDigest,
                blueprintsImported: $counts['blueprints'],
                mediaFilesImported: $counts['media'],
                documentsImported: $counts['documents'],
                revisionsImported: $counts['revisions'],
                placementsImported: $counts['placements'],
                formsImported: $counts['forms'],
                redirectsImported: $counts['routes'],
                settingsImported: $counts['settings'],
                releaseNo: $releaseNo,
                referenceMultisetVerified: true,
                documentIdMap: $remapper->all('document'),
                fileIdMap: $remapper->all('file'),
                placementIdMap: $remapper->all('placement'),
                formIdMap: $remapper->all('form'),
            );
        } catch (\Throwable $e) {
            if (! $jobCompleted) {
                $this->jobs->markFailed($job->jobId, $e instanceof BundleException ? $e->errorCode : 'import_failed');
            }
            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>|null  $report
     * @return array{
     *     idMap: array<string, array<string, string>>,
     *     completedSections: array<string, array{count: int, releaseNo?: ?int}>,
     *     latestRevisions: array<string, array<string, int>>
     * }
     */
    private function hydrateCheckpoint(?array $report): array
    {
        $raw = is_array($report['checkpoint'] ?? null) ? $report['checkpoint'] : [];

        /** @var array<string, array<string, string>> $idMap */
        $idMap = [];
        $rawIdMap = is_array($raw['idMap'] ?? null) ? $raw['idMap'] : [];
        foreach ($rawIdMap as $namespace => $entries) {
            if (! is_array($entries)) {
                continue;
            }
            $ns = (string) $namespace;
            foreach ($entries as $oldId => $newId) {
                if (is_string($newId)) {
                    $idMap[$ns][(string) $oldId] = $newId;
                }
            }
        }

        /** @var array<string, array{count: int, releaseNo?: ?int}> $completedSections */
        $completedSections = [];
        $rawCompleted = is_array($raw['completedSections'] ?? null) ? $raw['completedSections'] : [];
        foreach ($rawCompleted as $section => $meta) {
            if (! is_array($meta)) {
                continue;
            }
            $entry = [
                'count' => is_int($meta['count'] ?? null) ? $meta['count'] : 0,
            ];
            if (array_key_exists('releaseNo', $meta)) {
                $entry['releaseNo'] = is_int($meta['releaseNo']) ? $meta['releaseNo'] : null;
            }
            $completedSections[(string) $section] = $entry;
        }

        /** @var array<string, array<string, int>> $latestRevisions */
        $latestRevisions = [];
        $rawLatest = is_array($raw['latestRevisions'] ?? null) ? $raw['latestRevisions'] : [];
        foreach ($rawLatest as $docId => $locales) {
            if (! is_array($locales)) {
                continue;
            }
            foreach ($locales as $locale => $revNo) {
                if (is_int($revNo)) {
                    $latestRevisions[(string) $docId][(string) $locale] = $revNo;
                }
            }
        }

        return [
            'idMap' => $idMap,
            'completedSections' => $completedSections,
            'latestRevisions' => $latestRevisions,
        ];
    }

    /** @param list<mixed> $bpList */
    private function importBlueprints(ExecutionContext $ctx, string $jobId, array $bpList): int
    {
        $count = 0;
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
            $this->jobs->recordCursor($jobId, 'blueprints', $handle);
            $count++;
        }

        return $count;
    }

    /**
     * @param  list<mixed>  $mediaFiles
     * @param  array<string, string>  $blobs
     * @param  array<string, string>  $blobPaths
     */
    private function importMediaFiles(
        ExecutionContext $ctx,
        string $jobId,
        Principal $actor,
        array $mediaFiles,
        array $blobs,
        array $blobPaths,
        IdRemapper $remapper,
    ): int {
        $count = 0;
        $seen = [];
        foreach ($mediaFiles as $meta) {
            if (! is_array($meta) || ! is_string($meta['fileId'] ?? null)) {
                continue;
            }
            $oldFileId = strtolower($meta['fileId']);
            if (isset($seen[$oldFileId])) {
                continue;
            }
            $seen[$oldFileId] = true;

            if (array_key_exists($oldFileId, $blobPaths)) {
                $bytes = file_get_contents($blobPaths[$oldFileId]);
                if (! is_string($bytes)) {
                    throw new BundleException('blob_missing', 422, "Failed reading staged media blob '{$oldFileId}'.");
                }
            } else {
                $bytes = $blobs[$oldFileId];
            }
            $visibility = AssetVisibility::tryFrom(is_string($meta['visibility'] ?? null) ? $meta['visibility'] : 'public') ?? AssetVisibility::Public;
            $tags = is_array($meta['tags'] ?? null) ? array_values(array_map('strval', $meta['tags'])) : [];
            $upload = new AssetUpload(
                requestKey: "bundle-{$jobId}-{$oldFileId}",
                originalName: is_string($meta['originalName'] ?? null) ? $meta['originalName'] : "{$oldFileId}.bin",
                bytes: $bytes,
                declaredMimeType: is_string($meta['mimeType'] ?? null) ? $meta['mimeType'] : null,
                kind: is_string($meta['kind'] ?? null) ? $meta['kind'] : 'attachment',
                visibility: $visibility,
                altDefault: is_string($meta['altDefault'] ?? null) ? $meta['altDefault'] : '',
                title: is_string($meta['title'] ?? null) ? $meta['title'] : '',
                focalX: is_numeric($meta['focalX'] ?? null) ? (float) $meta['focalX'] : 0.5,
                focalY: is_numeric($meta['focalY'] ?? null) ? (float) $meta['focalY'] : 0.5,
                uploadedBy: $actor->principalId(),
                hasSvgPermission: true,
                tagSlugs: $tags,
            );

            $record = $this->assets->upload($ctx, $upload);
            unset($bytes);
            $remapper->registerExplicit('file', $oldFileId, $record->id);
            $this->jobs->recordCursor($jobId, 'media', $oldFileId);
            $count++;
        }

        return $count;
    }

    /** @param list<mixed> $docList */
    private function importDocuments(ExecutionContext $ctx, string $jobId, array $docList, IdRemapper $remapper): int
    {
        $count = 0;
        $seen = [];
        foreach ($docList as $doc) {
            if (! is_array($doc) || ! is_string($doc['documentId'] ?? null)) {
                continue;
            }
            $oldDocId = strtolower($doc['documentId']);
            if (isset($seen[$oldDocId])) {
                continue;
            }
            $seen[$oldDocId] = true;

            $newDocId = $remapper->map('document', $oldDocId);
            $kind = NodeKind::from(is_string($doc['kind'] ?? null) ? $doc['kind'] : 'page');
            $handle = is_string($doc['handle'] ?? null) ? $doc['handle'] : $newDocId;
            $parentId = is_string($doc['parentId'] ?? null) ? $remapper->lookup('document', $doc['parentId']) : null;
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
                    $this->documents->create(
                        ctx: $ctx,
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
                    );
                    $first = false;
                } else {
                    $this->documents->updateVariant($ctx, $newDocId, $locale, $slug, $title, $seoMeta, $customAttrs, $status);
                }
            }

            if ($first) {
                $this->documents->create(
                    ctx: $ctx,
                    handle: $handle,
                    kind: $kind,
                    locale: $ctx->locale,
                    slug: $handle,
                    title: $handle,
                    blueprintKey: $blueprintKey,
                    parentId: $parentId,
                    documentId: $newDocId,
                    sortOrder: $sortOrder,
                );
            }

            $this->jobs->recordCursor($jobId, 'documents', $oldDocId);
            $count++;
        }

        return $count;
    }

    /**
     * Imports sealed revisions in ascending order and verifies the persisted
     * `cms_references` multiset matches the remapped source multiset BEFORE any Release.
     *
     * @param  list<mixed>  $revList
     * @return array{0: int, 1: array<string, array<string, int>>}
     */
    private function importRevisionsAndVerifyReferences(
        ExecutionContext $ctx,
        string $jobId,
        Principal $actor,
        array $revList,
        IdRemapper $remapper,
    ): array {
        $count = 0;
        /** @var array<string, int> $draftVersions */
        $draftVersions = [];
        /** @var array<string, array<string, int>> $latest */
        $latest = [];

        foreach ($revList as $rev) {
            if (! is_array($rev) || ! is_string($rev['documentId'] ?? null)) {
                continue;
            }
            $oldDocId = strtolower($rev['documentId']);
            $locale = is_string($rev['locale'] ?? null) ? $rev['locale'] : $ctx->locale;
            $oldRevNo = is_int($rev['revision'] ?? null) ? $rev['revision'] : 1;
            $newDocId = $remapper->lookup('document', $oldDocId) ?? $remapper->map('document', $oldDocId);
            $extKey = "{$oldDocId}:{$locale}:r{$oldRevNo}";

            $rawDoc = is_array($rev['document'] ?? null) ? $this->stringKeyMap($rev['document']) : [];
            $remappedDoc = $remapper->remapDocumentPayload($rawDoc, $newDocId, $ctx->scope->scopeId);

            $draftKey = "{$newDocId}:{$locale}";
            $expectedDraftVer = $draftVersions[$draftKey] ?? 0;

            $receipt = $this->saveDraft->saveDocument(
                ctx: $ctx,
                patch: new DocumentDraftPatch(
                    documentId: $newDocId,
                    locale: $locale,
                    expectedVersion: $expectedDraftVer,
                    operationKey: "bundle-{$jobId}-{$oldDocId}-{$locale}-r{$oldRevNo}",
                    patch: $remappedDoc,
                ),
                principal: $actor,
            );
            $draftVersions[$draftKey] = $receipt->version;

            $sealed = $this->sealRevision->sealDocument(
                ctx: $ctx,
                request: new RevisionRequest(
                    documentId: $newDocId,
                    locale: $locale,
                    expectedDraftVersion: $receipt->version,
                    source: is_string($rev['source'] ?? null) ? $rev['source'] : 'site_bundle_v2',
                    format: is_int($rev['format'] ?? null) ? $rev['format'] : 1,
                    schemaVersion: is_int($rev['schemaVersion'] ?? null) ? $rev['schemaVersion'] : 1,
                ),
                principal: $actor,
            );

            // Verify exact cms_references multiset parity against remapped source references!
            $rawRefs = is_array($rev['references'] ?? null) ? $rev['references'] : [];
            $expectedEntries = [];
            $newSourceKey = "{$newDocId}/r{$sealed['revision']}";
            foreach ($rawRefs as $idx => $entry) {
                if (! is_array($entry) || ! is_string($entry['kind'] ?? null) || ! is_string($entry['target'] ?? null)) {
                    continue;
                }
                $expectedEntries[] = new ReferenceEntry(
                    sourceKey: $newSourceKey,
                    location: is_array($entry['location'] ?? null) ? $this->stringKeyMap($entry['location']) : [],
                    fieldId: is_string($entry['fieldId'] ?? null) ? $entry['fieldId'] : '',
                    kind: $entry['kind'],
                    target: $remapper->remapReferenceTarget($entry['kind'], $entry['target']),
                    ordinal: is_int($entry['ordinal'] ?? null) ? $entry['ordinal'] : (((int) $idx) + 1),
                );
            }
            $expectedSet = new ReferenceSet($expectedEntries);
            $persistedSet = $this->sealRevision->readReferences($ctx, $newDocId, $locale, $sealed['revision'], $newSourceKey);
            if (! $this->referenceMultisetsEqual($expectedSet, $persistedSet)) {
                $diff = $expectedSet->diffMultiset($persistedSet);
                throw new BundleException(
                    'reference_multiset_mismatch',
                    422,
                    "Reference multiset mismatch for imported document '{$newDocId}/{$locale}#{$sealed['revision']}'.",
                    $diff,
                );
            }

            $latest[$newDocId][$locale] = $sealed['revision'];

            $this->jobs->recordCursor($jobId, 'revisions', $extKey);
            $count++;
        }

        return [$count, $latest];
    }

    /** @param list<mixed> $placementList */
    private function importPlacements(ExecutionContext $ctx, string $jobId, array $placementList, IdRemapper $remapper): int
    {
        $count = 0;
        foreach ($placementList as $p) {
            if (! is_array($p) || ! is_string($p['fileId'] ?? null)) {
                continue;
            }
            $oldPlacementId = is_string($p['placementId'] ?? null) ? strtolower($p['placementId']) : '';
            $oldFileId = strtolower($p['fileId']);
            $newFileId = $remapper->lookup('file', $oldFileId);
            if ($newFileId === null) {
                throw new BundleException('missing_remapped_file', 422, "Placement references unknown source file '{$oldFileId}'.");
            }
            $rawOwnerId = is_string($p['ownerId'] ?? null) ? $p['ownerId'] : '';
            $newOwnerId = $remapper->lookup('document', $rawOwnerId) ?? $rawOwnerId;
            $visibility = AssetVisibility::tryFrom(is_string($p['visibility'] ?? null) ? $p['visibility'] : 'public') ?? AssetVisibility::Public;

            $newPlacementId = $this->placements->recordPlacement(
                ctx: $ctx,
                fileId: $newFileId,
                fileVersion: is_int($p['fileVersion'] ?? null) ? $p['fileVersion'] : 1,
                ownerKind: is_string($p['ownerKind'] ?? null) ? $p['ownerKind'] : 'cms.page',
                ownerId: $newOwnerId,
                slotKey: is_string($p['slotKey'] ?? null) ? $p['slotKey'] : 'default',
                visibility: $visibility,
                markPublished: (bool) ($p['published'] ?? false),
            );

            if ($oldPlacementId !== '') {
                $remapper->registerExplicit('placement', $oldPlacementId, $newPlacementId);
                $this->jobs->recordCursor($jobId, 'media', "placement:{$oldPlacementId}");
            }
            $count++;
        }

        return $count;
    }

    /** @param list<mixed> $formList */
    private function importForms(ExecutionContext $ctx, string $jobId, array $formList, IdRemapper $remapper): int
    {
        $count = 0;
        $seen = [];
        foreach ($formList as $f) {
            if (! is_array($f) || ! is_string($f['handle'] ?? null) || ! is_string($f['id'] ?? null)) {
                continue;
            }
            $oldId = strtolower($f['id']);
            if (isset($seen[$oldId])) {
                continue;
            }
            $seen[$oldId] = true;

            $newId = $remapper->map('form', $oldId);
            $this->forms->createForm(
                scope: $ctx,
                handle: $f['handle'],
                title: is_string($f['title'] ?? null) ? $f['title'] : $f['handle'],
                schemaJson: is_array($f['schemaJson'] ?? null) ? $this->stringKeyMap($f['schemaJson']) : [],
                retentionDays: is_int($f['retentionDays'] ?? null) ? $f['retentionDays'] : 90,
                notifyConfig: is_array($f['notifyConfig'] ?? null) ? $this->stringKeyMap($f['notifyConfig']) : [],
                webhookEvent: is_string($f['webhookEvent'] ?? null) ? $f['webhookEvent'] : null,
                isActive: (bool) ($f['isActive'] ?? true),
                id: $newId,
            );
            $this->jobs->recordCursor($jobId, 'forms', $oldId);
            $count++;
        }

        return $count;
    }

    /** @param list<mixed> $redirectList */
    private function importRedirects(ExecutionContext $ctx, string $jobId, array $redirectList): int
    {
        $count = 0;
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
            $this->jobs->recordCursor($jobId, 'routes', "{$locale}:{$sourcePath}");
            $count++;
        }

        return $count;
    }

    /** @param list<mixed> $settingsList */
    private function importSettings(ExecutionContext $ctx, string $jobId, array $settingsList): int
    {
        $count = 0;
        foreach ($settingsList as $s) {
            if (! is_array($s) || ! is_string($s['namespace'] ?? null) || ! is_string($s['settingKey'] ?? null)) {
                continue;
            }
            $ns = $s['namespace'];
            $key = $s['settingKey'];
            $this->settings->put(
                scopeType: 'site',
                tenantId: $ctx->tenantId,
                scopeId: $ctx->scope->scopeId,
                namespace: $ns,
                settingKey: $key,
                value: $s['value'] ?? null,
                isSecret: false,
                publicSafe: (bool) ($s['publicSafe'] ?? false),
                autoload: (bool) ($s['autoload'] ?? false),
            );
            $this->jobs->recordCursor($jobId, 'settings', "{$ns}.{$key}");
            $count++;
        }

        return $count;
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

        $docMap = $latestRevisions;

        $routeEntries = [];
        $externalPathToLocale = [];
        $sitemap = [];
        foreach ($compiledRoutes as $row) {
            if (! is_array($row) || ! is_string($row['normalized_path'] ?? null) || ! is_string($row['locale'] ?? null)) {
                continue;
            }
            $rawTarget = is_string($row['target'] ?? null) ? $row['target'] : '';
            $remappedTarget = $remapper->lookup('document', $rawTarget) ?? $rawTarget;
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

        $routeMap = new RouteMap(
            entries: $routeEntries,
            externalPathToLocale: $externalPathToLocale,
            canonicalDomain: $canonicalDomain,
            domainAliases: [],
            reservedSubtrees: [],
            sitemap: $sitemap,
            routesHash: $routesHash,
        );

        $remappedPlacements = array_values($remapper->all('placement'));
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
            placements: $remappedPlacements,
            canonicalDomain: $canonicalDomain,
        );

        $conn = $this->releases->db();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $conn->transaction(function () use ($ctx, $actor, $jobId, $manifest, $routeMap, $remappedPlacements, $conn, $now): void {
            $this->releases->ensureHead($ctx);
            $head = $this->releases->head($ctx);
            if ($head->releaseNo !== null) {
                throw new BundleException('target_site_not_empty', 409, 'Target site already has a published release.');
            }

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

            foreach ($remappedPlacements as $placementId) {
                $this->placements->confirmPublished($ctx->installationId, $ctx->scope->scopeId, $placementId);
            }

            if (! $this->releases->advance($ctx, new ExpectedHead(null), $manifest)) {
                throw new BundleException('release_head_cas_failed', 409, 'Failed to advance pub_release_heads for imported bundle.');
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
