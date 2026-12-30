<?php

declare(strict_types=1);

namespace FlexCMS\Migrate\SiteBundle;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Content\Blueprints\BlueprintRepository;
use FlexCMS\Content\Blueprints\Compiler\CompileType;
use FlexCMS\Content\Blueprints\Field;
use FlexCMS\Content\Blueprints\TypeDefinition;
use FlexCMS\Content\Documents\DocumentManager;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\ReferenceEntry;
use FlexCMS\Content\Documents\ReferenceSet;
use FlexCMS\Content\Editing\DocumentDraftPatch;
use FlexCMS\Content\Editing\RevisionRequest;
use FlexCMS\Content\Editing\SaveDraft;
use FlexCMS\Content\Editing\SealRevision;
use FlexCMS\Dam\Contracts\AssetManager;
use FlexCMS\Dam\Data\AssetUpload;
use FlexCMS\Dam\Enums\AssetVisibility;
use FlexCMS\Forms\FormsRepository;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Settings\CascadeSettingsStore;
use FlexCMS\Media\Usage\PlacementRepository;
use FlexCMS\Migrate\Data\MigrationCursor;
use FlexCMS\Migrate\Exceptions\MigrateException;
use FlexCMS\Migrate\Persistence\MigrationJobRepository;
use FlexCMS\Publication\Contracts\ReleaseRepository;
use FlexCMS\Publication\Data\ExpectedHead;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\RouteEntry;
use FlexCMS\Publication\Data\RouteMap;
use FlexCMS\Publication\Redirects\RedirectRepository;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Graph importer for `SiteBundle` v2.0 archives.
 * Enforces SHA-256 verification of all sections and blobs before any write,
 * remaps UUIDv7s via `IdRemapper`, verifies exact `cms_references` multiset
 * parity before creating the first Release, and records progress in `mig_jobs`/`mig_cursors`.
 */
final readonly class SiteBundleImporter
{
    public function __construct(
        private MigrationJobRepository $jobs,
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
    ) {}

    /**
     * Read-only archive integrity check verifying `manifest.json`, all 8 section SHA-256 digests,
     * and all media blob SHA-256 digests without mutating the database.
     *
     * @return array{manifest: BundleManifestV2, sectionCounts: array<string, int>, blobCount: int}
     */
    public function verifyArchive(string $archivePath): array
    {
        [$manifest, $sections, $blobs] = $this->readAndVerifyArchive($archivePath);

        $sectionCounts = [];
        foreach (BundleManifestV2::SECTIONS as $section) {
            $value = $sections[$section] ?? [];
            $sectionCounts[$section] = is_array($value) ? count($value) : 0;
        }

        return [
            'manifest' => $manifest,
            'sectionCounts' => $sectionCounts,
            'blobCount' => count($blobs),
        ];
    }

    public function importFromArchive(
        ExecutionContext $ctx,
        Principal $actor,
        string $archivePath,
        ?string $jobId = null,
    ): SiteBundleImportReport {
        [$manifest, $sections, $blobs] = $this->readAndVerifyArchive($archivePath);

        return $this->import($ctx, $actor, $manifest, $sections, $blobs, $jobId, rawVerified: true);
    }

    /**
     * @return array{0: BundleManifestV2, 1: array<string, mixed>, 2: array<string, string>}
     */
    private function readAndVerifyArchive(string $archivePath): array
    {
        if (! is_file($archivePath)) {
            throw new MigrateException('archive_missing', 404, "SiteBundle archive not found: '{$archivePath}'.");
        }

        $zip = new ZipArchive;
        if ($zip->open($archivePath, ZipArchive::CHECKCONS) !== true) {
            throw new MigrateException('archive_corrupt', 422, "Failed to open SiteBundle archive '{$archivePath}'.");
        }

        try {
            $rawManifest = $zip->getFromName('manifest.json');
            if (! is_string($rawManifest)) {
                throw new MigrateException('manifest_missing', 422, 'Archive is missing manifest.json.');
            }
            $manifestArr = json_decode($rawManifest, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($manifestArr)) {
                throw new MigrateException('manifest_invalid', 422, 'manifest.json must decode to an object.');
            }
            $manifest = BundleManifestV2::fromArray($this->stringKeyMap($manifestArr));

            $sections = [];
            foreach (BundleManifestV2::SECTIONS as $section) {
                $rawSection = $zip->getFromName("{$section}/data.json");
                if (! is_string($rawSection)) {
                    throw new MigrateException('section_missing', 422, "Archive is missing section '{$section}/data.json'.");
                }
                // Verify raw canonical SHA-256 BEFORE any database mutation!
                $manifest->verifySection($section, $rawSection);
                $decoded = json_decode($rawSection, true, flags: JSON_THROW_ON_ERROR);
                $sections[$section] = $decoded;
            }

            $blobs = [];
            $mediaSection = is_array($sections['media'] ?? null) ? $sections['media'] : [];
            $mediaFiles = is_array($mediaSection['files'] ?? null) ? $mediaSection['files'] : [];
            foreach ($mediaFiles as $fileMeta) {
                if (! is_array($fileMeta) || ! is_string($fileMeta['fileId'] ?? null)) {
                    continue;
                }
                $oldFileId = strtolower($fileMeta['fileId']);
                $blobBytes = $zip->getFromName("media/blobs/{$oldFileId}.bin");
                if (! is_string($blobBytes)) {
                    throw new MigrateException('blob_missing', 422, "Archive is missing media blob for '{$oldFileId}'.");
                }
                $expectedSha = is_string($fileMeta['sha256'] ?? null) ? $fileMeta['sha256'] : '';
                $actualSha = hash('sha256', $blobBytes);
                if ($expectedSha === '' || ! hash_equals($expectedSha, $actualSha)) {
                    throw new MigrateException('blob_digest_mismatch', 422, "SHA-256 mismatch for media blob '{$oldFileId}'.");
                }
                $blobs[$oldFileId] = $blobBytes;
            }
        } finally {
            $zip->close();
        }

        return [$manifest, $sections, $blobs];
    }

    /**
     * @param  array<string, mixed>  $sections
     * @param  array<string, string>  $blobs
     */
    public function import(
        ExecutionContext $ctx,
        Principal $actor,
        BundleManifestV2 $manifest,
        array $sections,
        array $blobs = [],
        ?string $jobId = null,
        bool $rawVerified = false,
    ): SiteBundleImportReport {
        // 1. Fail-closed verification of ALL 8 sections & ALL media blobs BEFORE any DB write!
        foreach (BundleManifestV2::SECTIONS as $section) {
            if (! array_key_exists($section, $sections)) {
                throw new MigrateException('section_missing', 422, "Missing section '{$section}'.");
            }
            if (! $rawVerified) {
                $manifest->verifySection($section, BundleManifestV2::canonicalJson($sections[$section]));
            }
        }

        $mediaSection = is_array($sections['media'] ?? null) ? $sections['media'] : [];
        $mediaFiles = is_array($mediaSection['files'] ?? null) ? $mediaSection['files'] : [];
        foreach ($mediaFiles as $fileMeta) {
            if (! is_array($fileMeta) || ! is_string($fileMeta['fileId'] ?? null)) {
                continue;
            }
            $oldFileId = strtolower($fileMeta['fileId']);
            $expectedSha = is_string($fileMeta['sha256'] ?? null) ? $fileMeta['sha256'] : '';
            if (! array_key_exists($oldFileId, $blobs)) {
                throw new MigrateException('blob_missing', 422, "Missing media blob '{$oldFileId}'.");
            }
            $actualSha = hash('sha256', $blobs[$oldFileId]);
            if ($expectedSha === '' || ! hash_equals($expectedSha, $actualSha)) {
                throw new MigrateException('blob_digest_mismatch', 422, "SHA-256 mismatch for media blob '{$oldFileId}'.");
            }
        }

        $job = $this->jobs->requireOrStartJob($ctx, 'site_bundle_v2', 'import', $actor->principalId(), $jobId, $manifest->bundleDigest);

        try {
            $remapper = new IdRemapper;

            // Pre-map all documents and forms so forward references resolve deterministically.
            $docList = is_array($sections['documents'] ?? null) ? $sections['documents'] : [];
            foreach ($docList as $doc) {
                if (is_array($doc) && is_string($doc['documentId'] ?? null)) {
                    $remapper->map('document', $doc['documentId']);
                }
            }
            $formList = is_array($sections['forms'] ?? null) ? $sections['forms'] : [];
            foreach ($formList as $form) {
                if (is_array($form) && is_string($form['id'] ?? null)) {
                    $remapper->map('form', $form['id']);
                }
            }

            // 2. Import Blueprints
            $bpList = is_array($sections['blueprints'] ?? null) ? array_values($sections['blueprints']) : [];
            $bpCount = $this->importBlueprints($ctx, $job->id, $bpList);

            // 3. Import Media Files (capturing AssetManager's generated UUIDv7)
            $mediaCount = $this->importMediaFiles($ctx, $job->id, $actor, array_values($mediaFiles), $blobs, $remapper);

            // Verify zero collisions between source and remapped IDs
            $remapper->assertNoSourceCollisions('document');
            $remapper->assertNoSourceCollisions('file');
            $remapper->assertNoSourceCollisions('form');

            // 4. Import Documents & Variants (topological parent-first order)
            $docList = array_values($docList);
            $docCount = $this->importDocuments($ctx, $job->id, $docList, $remapper);

            // 5. Import Revisions & verify cms_references multiset BEFORE first Release!
            $revList = is_array($sections['revisions'] ?? null) ? array_values($sections['revisions']) : [];
            [$revCount, $latestRevByDoc] = $this->importRevisionsAndVerifyReferences($ctx, $job->id, $actor, $revList, $remapper);

            // 6. Rebuild cms_med_placements with remapped fileId and ownerId
            $placementList = is_array($mediaSection['placements'] ?? null) ? array_values($mediaSection['placements']) : [];
            $placementCount = $this->importPlacements($ctx, $job->id, $placementList, $remapper);

            // 7. Import Forms
            $formList = array_values($formList);
            $formCount = $this->importForms($ctx, $job->id, $formList, $remapper);

            // 8. Import Redirects
            $routesSection = is_array($sections['routes'] ?? null) ? $sections['routes'] : [];
            $redirectList = is_array($routesSection['redirects'] ?? null) ? array_values($routesSection['redirects']) : [];
            $redirectCount = $this->importRedirects($ctx, $job->id, $redirectList);

            // 9. Import non-secret site settings
            $settingsList = is_array($sections['settings'] ?? null) ? array_values($sections['settings']) : [];
            $settingsCount = $this->importSettings($ctx, $job->id, $settingsList);

            // 10. Create initial Release (release_no = 1) ONLY AFTER reference multiset verification!
            $releaseSection = is_array($sections['releases'] ?? null) ? $this->stringKeyMap($sections['releases']) : [];
            $compiledRoutes = is_array($routesSection['compiled'] ?? null) ? array_values($routesSection['compiled']) : [];
            $releaseNo = $this->publishInitialRelease(
                ctx: $ctx,
                actor: $actor,
                jobId: $job->id,
                releaseSection: $releaseSection,
                compiledRoutes: $compiledRoutes,
                latestRevByDoc: $latestRevByDoc,
                remapper: $remapper,
            );

            $this->jobs->markCompleted($job->id, [
                'blueprints' => $bpCount,
                'mediaFiles' => $mediaCount,
                'documents' => $docCount,
                'revisions' => $revCount,
                'placements' => $placementCount,
                'forms' => $formCount,
                'redirects' => $redirectCount,
                'settings' => $settingsCount,
                'releaseNo' => $releaseNo,
                'referenceMultisetVerified' => true,
            ], $manifest->bundleDigest);

            return new SiteBundleImportReport(
                jobId: $job->id,
                bundleDigest: $manifest->bundleDigest,
                blueprintsImported: $bpCount,
                mediaFilesImported: $mediaCount,
                documentsImported: $docCount,
                revisionsImported: $revCount,
                placementsImported: $placementCount,
                formsImported: $formCount,
                redirectsImported: $redirectCount,
                settingsImported: $settingsCount,
                releaseNo: $releaseNo,
                referenceMultisetVerified: true,
                documentIdMap: $remapper->all('document'),
                fileIdMap: $remapper->all('file'),
                placementIdMap: $remapper->all('placement'),
                formIdMap: $remapper->all('form'),
            );
        } catch (\Throwable $e) {
            $this->jobs->markFailed($job->id, $e instanceof MigrateException ? $e->errorCode : 'import_failed');
            throw $e;
        }
    }

    /** @param list<mixed> $bpList */
    private function importBlueprints(ExecutionContext $ctx, string $jobId, array $bpList): int
    {
        $count = 0;
        foreach ($bpList as $bp) {
            if (! is_array($bp) || ! is_string($bp['handle'] ?? null) || ! is_array($bp['definition'] ?? null)) {
                continue;
            }
            $handle = $bp['handle'];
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
                package: is_string($def['package'] ?? null) ? $def['package'] : 'flexcms/migrate',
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
            $this->jobs->recordCursor($jobId, 'blueprint', $handle, $handle, hash('sha256', BundleManifestV2::canonicalJson($bp)));
            $count++;
        }

        return $count;
    }

    /**
     * @param  list<mixed>  $mediaFiles
     * @param  array<string, string>  $blobs
     */
    private function importMediaFiles(
        ExecutionContext $ctx,
        string $jobId,
        Principal $actor,
        array $mediaFiles,
        array $blobs,
        IdRemapper $remapper,
    ): int {
        $count = 0;
        foreach ($mediaFiles as $meta) {
            if (! is_array($meta) || ! is_string($meta['fileId'] ?? null)) {
                continue;
            }
            $oldFileId = strtolower($meta['fileId']);
            $existing = $this->jobs->findCursor($jobId, 'media_file', $oldFileId);
            if ($existing instanceof MigrationCursor) {
                $remapper->registerExplicit('file', $oldFileId, $existing->localId);

                continue;
            }

            $bytes = $blobs[$oldFileId];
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
            $remapper->registerExplicit('file', $oldFileId, $record->id);
            $this->jobs->recordCursor($jobId, 'media_file', $oldFileId, $record->id, hash('sha256', $bytes));
            $count++;
        }

        return $count;
    }

    /** @param list<mixed> $docList */
    private function importDocuments(ExecutionContext $ctx, string $jobId, array $docList, IdRemapper $remapper): int
    {
        $count = 0;
        foreach ($docList as $doc) {
            if (! is_array($doc) || ! is_string($doc['documentId'] ?? null)) {
                continue;
            }
            $oldDocId = strtolower($doc['documentId']);
            $newDocId = $remapper->map('document', $oldDocId);
            if ($this->jobs->findCursor($jobId, 'document', $oldDocId) instanceof MigrationCursor) {
                continue;
            }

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

            $this->jobs->recordCursor($jobId, 'document', $oldDocId, $newDocId, hash('sha256', BundleManifestV2::canonicalJson($doc)));
            $count++;
        }

        return $count;
    }

    /**
     * Imports sealed revisions in ascending order and verifies the persisted
     * `cms_references` multiset matches the remapped source multiset BEFORE any Release.
     *
     * @param  list<mixed>  $revList
     * @return array{0: int, 1: array<string, array<string, array{revision: int, document: array<string, mixed>}>>}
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
        /** @var array<string, array<string, array{revision: int, document: array<string, mixed>}>> $latest */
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

            $receipt = $this->saveDraft->handle(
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

            $sealed = $this->sealRevision->handle(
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
                throw new MigrateException(
                    'reference_multiset_mismatch',
                    422,
                    "Reference multiset mismatch for imported document '{$newDocId}/{$locale}#{$sealed['revision']}'.",
                    $diff,
                );
            }

            $latest[$newDocId][$locale] = [
                'revision' => $sealed['revision'],
                'document' => $remappedDoc,
            ];

            $this->jobs->recordCursor($jobId, 'revision', $extKey, "{$newDocId}:{$locale}:r{$sealed['revision']}", hash('sha256', BundleManifestV2::canonicalJson($rev)));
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
                throw new MigrateException('missing_remapped_file', 422, "Placement references unknown source file '{$oldFileId}'.");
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
                $this->jobs->recordCursor($jobId, 'placement', $oldPlacementId, $newPlacementId, hash('sha256', BundleManifestV2::canonicalJson($p)));
            }
            $count++;
        }

        return $count;
    }

    /** @param list<mixed> $formList */
    private function importForms(ExecutionContext $ctx, string $jobId, array $formList, IdRemapper $remapper): int
    {
        $count = 0;
        foreach ($formList as $f) {
            if (! is_array($f) || ! is_string($f['handle'] ?? null) || ! is_string($f['id'] ?? null)) {
                continue;
            }
            $oldId = strtolower($f['id']);
            if ($this->jobs->findCursor($jobId, 'form', $oldId) instanceof MigrationCursor) {
                continue;
            }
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
            $this->jobs->recordCursor($jobId, 'form', $oldId, $newId, hash('sha256', BundleManifestV2::canonicalJson($f)));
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
            $this->jobs->recordCursor($jobId, 'redirect', "{$locale}:{$sourcePath}", $targetPath, hash('sha256', BundleManifestV2::canonicalJson($r)));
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
            $this->jobs->recordCursor($jobId, 'setting', "{$ns}.{$key}", "{$ns}.{$key}", hash('sha256', BundleManifestV2::canonicalJson($s)));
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
     * @param  array<string, array<string, array{revision: int, document: array<string, mixed>}>>  $latestRevByDoc
     */
    private function publishInitialRelease(
        ExecutionContext $ctx,
        Principal $actor,
        string $jobId,
        array $releaseSection,
        array $compiledRoutes,
        array $latestRevByDoc,
        IdRemapper $remapper,
    ): ?int {
        if ($latestRevByDoc === [] && $compiledRoutes === []) {
            return null;
        }

        $activeRaw = is_array($releaseSection['activeManifest'] ?? null) ? $releaseSection['activeManifest'] : [];
        $releaseTag = is_string($activeRaw['release'] ?? null) && $activeRaw['release'] !== '' ? $activeRaw['release'] : 'b1';
        $theme = is_string($activeRaw['theme'] ?? null) && $activeRaw['theme'] !== '' ? $activeRaw['theme'] : 'agency';
        $canonicalDomain = is_string($activeRaw['canonicalDomain'] ?? null) ? $activeRaw['canonicalDomain'] : '';

        $docMap = [];
        foreach ($latestRevByDoc as $docId => $locales) {
            foreach ($locales as $locale => $entry) {
                $docMap[$docId][$locale] = $entry['revision'];
            }
        }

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
                throw new MigrateException('target_site_not_empty', 409, 'Target site already has a published release.');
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
                throw new MigrateException('release_head_cas_failed', 409, 'Failed to advance pub_release_heads for imported bundle.');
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
}
