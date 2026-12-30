<?php

declare(strict_types=1);

namespace FlexCMS\Migrate\Importers;

use Closure;
use FlexCMS\Content\Blueprints\BlueprintRepository;
use FlexCMS\Content\Blueprints\Compiler\CompileType;
use FlexCMS\Content\Blueprints\Field;
use FlexCMS\Content\Blueprints\TypeDefinition;
use FlexCMS\Content\Documents\DocumentManager;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Editing\DocumentDraftPatch;
use FlexCMS\Content\Editing\RevisionRequest;
use FlexCMS\Content\Editing\SaveDraft;
use FlexCMS\Content\Editing\SealRevision;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Migrate\Data\ImportReport;
use FlexCMS\Migrate\Data\MigrationCursor;
use FlexCMS\Migrate\Exceptions\MigrateException;
use FlexCMS\Migrate\Internal\HtmlToMarkdown;
use FlexCMS\Migrate\Persistence\MigrationJobRepository;
use FlexCMS\Publication\Redirects\RedirectRepository;

/**
 * Resumable 1C-Bitrix importer backed by `mig_jobs` and `mig_cursors`.
 * Maps infoblocks -> Blueprints, sections -> Section documents, elements -> Page documents.
 */
final readonly class BitrixImporter
{
    public function __construct(
        private MigrationJobRepository $jobs,
        private BlueprintRepository $blueprints,
        private CompileType $compileType,
        private DocumentManager $documents,
        private SaveDraft $saveDraft,
        private SealRevision $sealRevision,
        private ?RedirectRepository $redirects = null,
    ) {}

    /**
     * @param  array<string, mixed>|string  $payload  Structured Bitrix export array or JSON string
     * @param  ?Closure(string, string, int): void  $onStep  Optional callback (entityKind, externalId, processedCount)
     */
    public function import(
        ExecutionContext $ctx,
        Principal $actor,
        array|string $payload,
        ?string $jobId = null,
        ?Closure $onStep = null,
    ): ImportReport {
        if (is_string($payload)) {
            $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                throw new MigrateException('invalid_bitrix_payload', 422, 'Bitrix JSON payload must decode to an object.');
            }
            $rawDigest = hash('sha256', $payload);
            $data = $decoded;
        } else {
            $data = $payload;
            $rawDigest = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }

        $resumed = $jobId !== null && $jobId !== '';
        $job = $this->jobs->requireOrStartJob($ctx, 'bitrix', 'import', $actor->principalId(), $jobId, $rawDigest);

        $counts = [
            'iblocks' => 0,
            'sections' => 0,
            'elements' => 0,
        ];
        $skipped = 0;
        $processed = 0;

        try {
            // 1. Infoblocks -> Blueprints
            /** @var array<string, string> $iblockHandles */
            $iblockHandles = [];
            $iblocks = is_array($data['iblocks'] ?? null) ? $data['iblocks'] : [];
            foreach ($iblocks as $ib) {
                if (! is_array($ib) || ! is_string($ib['code'] ?? null)) {
                    continue;
                }
                $code = $ib['code'];
                $handle = $this->sanitizeBlueprintHandle($code);
                $iblockHandles[$code] = $handle;

                if ($this->jobs->findCursor($job->id, 'bitrix_iblock', $code) instanceof MigrationCursor) {
                    $skipped++;

                    continue;
                }

                $fields = [];
                $rawProps = is_array($ib['properties'] ?? null) ? $ib['properties'] : [];
                foreach ($rawProps as $prop) {
                    if (! is_array($prop) || ! is_string($prop['code'] ?? null)) {
                        continue;
                    }
                    $propCol = $this->sanitizeIdentifier($prop['code']);
                    $propType = is_string($prop['type'] ?? null) ? strtoupper($prop['type']) : 'S';
                    $label = is_string($prop['name'] ?? null) ? $prop['name'] : $prop['code'];
                    if ($propType === 'N') {
                        $fields[] = Field::integer("{$handle}.{$propCol}", $propCol)->label($label)->exposeAs($propCol);
                    } else {
                        $max = is_int($prop['max'] ?? null) && $prop['max'] > 0 ? $prop['max'] : 255;
                        $fields[] = Field::text("{$handle}.{$propCol}", $propCol, $max)->label($label)->exposeAs($propCol);
                    }
                }

                $primaryTable = 'ct_'.$handle;
                $type = new TypeDefinition(
                    typeKey: "bitrix.{$handle}",
                    package: 'flexcms/migrate',
                    tablePrefix: 'ct',
                    primaryTable: $primaryTable,
                    schemaVersion: 1,
                    fields: $fields,
                    tables: [$primaryTable],
                    indexes: [],
                    constraints: [],
                    views: [],
                );

                $plan = $this->compileType->handle($type);
                $this->blueprints->upsert($ctx, $handle, $type, $plan->lock, 'physical');
                $this->jobs->recordCursor($job->id, 'bitrix_iblock', $code, $handle, hash('sha256', json_encode($ib, JSON_THROW_ON_ERROR)));
                $counts['iblocks']++;
                $processed++;
                if ($onStep instanceof Closure) {
                    $onStep('bitrix_iblock', $code, $processed);
                }
            }

            // 2. Sections -> Section documents
            /** @var array<string, string> $sectionIdMap */
            $sectionIdMap = [];
            $sections = is_array($data['sections'] ?? null) ? $data['sections'] : [];
            foreach ($sections as $sec) {
                if (! is_array($sec) || ! is_string($sec['xmlId'] ?? null)) {
                    continue;
                }
                $xmlId = $sec['xmlId'];
                $existing = $this->jobs->findCursor($job->id, 'bitrix_section', $xmlId);
                if ($existing instanceof MigrationCursor) {
                    $sectionIdMap[$xmlId] = $existing->localId;
                    $skipped++;

                    continue;
                }

                $iblockCode = is_string($sec['iblockCode'] ?? null) ? $sec['iblockCode'] : '';
                $bpHandle = $iblockHandles[$iblockCode] ?? ($iblockCode !== '' ? $this->sanitizeBlueprintHandle($iblockCode) : null);
                $slug = $this->sanitizeSlug(is_string($sec['code'] ?? null) && $sec['code'] !== '' ? $sec['code'] : $xmlId);
                $title = is_string($sec['name'] ?? null) && $sec['name'] !== '' ? $sec['name'] : $slug;
                $parentXmlId = is_string($sec['parentXmlId'] ?? null) ? $sec['parentXmlId'] : null;
                $parentLocalId = $parentXmlId !== null ? ($sectionIdMap[$parentXmlId] ?? null) : null;
                $seo = is_array($sec['seo'] ?? null) ? $this->stringKeyMap($sec['seo']) : ['title' => $title];

                $created = $this->documents->create(
                    ctx: $ctx,
                    handle: $this->sanitizeHandle("bx-sec-{$xmlId}"),
                    kind: NodeKind::Section,
                    locale: $ctx->locale,
                    slug: $slug,
                    title: $title,
                    blueprintKey: $bpHandle,
                    parentId: $parentLocalId,
                    seoMeta: $seo,
                    customAttrs: ['bitrixXmlId' => $xmlId],
                    status: 'published',
                );
                $localId = is_string($created['documentId'] ?? null) ? $created['documentId'] : '';
                $sectionIdMap[$xmlId] = $localId;

                $draft = $this->saveDraft->handle(
                    ctx: $ctx,
                    patch: new DocumentDraftPatch($localId, $ctx->locale, 0, "bx-sec-{$job->id}-{$xmlId}", [
                        'format' => 1,
                        'schemaVersion' => 1,
                        'slug' => $slug,
                        'seo' => $seo,
                    ]),
                    principal: $actor,
                );
                $this->sealRevision->handle($ctx, new RevisionRequest($localId, $ctx->locale, $draft->version, 'bitrix'), null, $actor);

                $this->jobs->recordCursor($job->id, 'bitrix_section', $xmlId, $localId, hash('sha256', json_encode($sec, JSON_THROW_ON_ERROR)));
                $counts['sections']++;
                $processed++;
                if ($onStep instanceof Closure) {
                    $onStep('bitrix_section', $xmlId, $processed);
                }
            }

            // 3. Elements -> Page documents
            $elements = is_array($data['elements'] ?? null) ? $data['elements'] : [];
            foreach ($elements as $el) {
                if (! is_array($el) || ! is_string($el['xmlId'] ?? null)) {
                    continue;
                }
                $xmlId = $el['xmlId'];
                if ($this->jobs->findCursor($job->id, 'bitrix_element', $xmlId) instanceof MigrationCursor) {
                    $skipped++;

                    continue;
                }

                $iblockCode = is_string($el['iblockCode'] ?? null) ? $el['iblockCode'] : '';
                $bpHandle = $iblockHandles[$iblockCode] ?? ($iblockCode !== '' ? $this->sanitizeBlueprintHandle($iblockCode) : null);
                $sectionXmlId = is_string($el['sectionXmlId'] ?? null) ? $el['sectionXmlId'] : null;
                $parentLocalId = $sectionXmlId !== null ? ($sectionIdMap[$sectionXmlId] ?? null) : null;
                $slug = $this->sanitizeSlug(is_string($el['code'] ?? null) && $el['code'] !== '' ? $el['code'] : $xmlId);
                $title = is_string($el['name'] ?? null) && $el['name'] !== '' ? $el['name'] : $slug;
                $seo = is_array($el['seo'] ?? null) ? $this->stringKeyMap($el['seo']) : ['title' => $title, 'index' => true];
                $props = is_array($el['properties'] ?? null) ? $this->stringKeyMap($el['properties']) : [];
                $detailText = is_string($el['detailText'] ?? null) ? $el['detailText'] : '';
                $previewText = is_string($el['previewText'] ?? null) ? $el['previewText'] : '';

                $created = $this->documents->create(
                    ctx: $ctx,
                    handle: $this->sanitizeHandle("bx-el-{$xmlId}"),
                    kind: NodeKind::Page,
                    locale: $ctx->locale,
                    slug: $slug,
                    title: $title,
                    blueprintKey: $bpHandle,
                    parentId: $parentLocalId,
                    seoMeta: $seo,
                    customAttrs: array_merge($props, ['bitrixXmlId' => $xmlId, 'previewText' => $previewText]),
                    status: 'published',
                );
                $localId = is_string($created['documentId'] ?? null) ? $created['documentId'] : '';

                $combinedHtml = trim($previewText) !== '' && trim($detailText) !== ''
                    ? $previewText."\n\n".$detailText
                    : ($detailText !== '' ? $detailText : $previewText);
                $markdown = HtmlToMarkdown::convert($combinedHtml, $title);

                $draft = $this->saveDraft->handle(
                    ctx: $ctx,
                    patch: new DocumentDraftPatch($localId, $ctx->locale, 0, "bx-el-{$job->id}-{$xmlId}", [
                        'format' => 1,
                        'schemaVersion' => 1,
                        'slug' => $slug,
                        'seo' => $seo,
                        'slots' => [
                            'main' => [
                                [
                                    'instance' => "bx-body-{$slug}",
                                    'type' => 'core.rich-text',
                                    'schemaVersion' => 1,
                                    'overrides' => [
                                        'markdown' => $markdown,
                                    ],
                                ],
                            ],
                        ],
                    ]),
                    principal: $actor,
                );
                $this->sealRevision->handle($ctx, new RevisionRequest($localId, $ctx->locale, $draft->version, 'bitrix'), null, $actor);

                $legacyUrl = is_string($el['detailPageUrl'] ?? null) ? trim($el['detailPageUrl']) : '';
                if ($legacyUrl !== '' && $this->redirects instanceof RedirectRepository) {
                    $parsedPath = parse_url($legacyUrl, PHP_URL_PATH);
                    $oldPath = is_string($parsedPath) && $parsedPath !== '' ? '/'.trim($parsedPath, '/') : '';
                    $newPath = '/'.$slug;
                    if (! in_array($oldPath, ['', '/', $newPath], true)) {
                        $redirExt = "{$ctx->locale}:{$oldPath}";
                        if (! $this->jobs->findCursor($job->id, 'bitrix_redirect', $redirExt) instanceof MigrationCursor) {
                            $this->redirects->upsert($ctx, $oldPath, $newPath, 301, true, $ctx->locale);
                            $this->jobs->recordCursor($job->id, 'bitrix_redirect', $redirExt, $newPath, hash('sha256', "{$oldPath}->{$newPath}"));
                            $counts['redirects'] = ($counts['redirects'] ?? 0) + 1;
                        }
                    }
                }

                $this->jobs->recordCursor($job->id, 'bitrix_element', $xmlId, $localId, hash('sha256', json_encode($el, JSON_THROW_ON_ERROR)));
                $counts['elements']++;
                $processed++;
                if ($onStep instanceof Closure) {
                    $onStep('bitrix_element', $xmlId, $processed);
                }
            }

            $this->jobs->markCompleted($job->id, $counts + ['skippedByCursor' => $skipped]);

            return new ImportReport(
                jobId: $job->id,
                sourceKind: 'bitrix',
                resumed: $resumed,
                counts: $counts,
                skippedByCursor: $skipped,
            );
        } catch (\Throwable $e) {
            $this->jobs->markFailed($job->id, $e instanceof MigrateException ? $e->errorCode : 'bitrix_import_interrupted', $counts + ['skippedByCursor' => $skipped]);
            throw $e;
        }
    }

    private function sanitizeBlueprintHandle(string $raw): string
    {
        $clean = strtolower((string) preg_replace('/[^a-z0-9_]+/', '_', trim($raw)));
        $clean = trim($clean, '_');
        if ($clean === '' || ! ctype_alpha($clean[0])) {
            $clean = 'ib_'.$clean;
        }

        return substr($clean, 0, 50);
    }

    private function sanitizeIdentifier(string $raw): string
    {
        $clean = strtolower((string) preg_replace('/[^a-z0-9_]+/', '_', trim($raw)));
        $clean = trim($clean, '_');
        if ($clean === '' || ! ctype_alpha($clean[0])) {
            $clean = 'p_'.$clean;
        }

        return substr($clean, 0, 50);
    }

    private function sanitizeSlug(string $raw): string
    {
        $clean = strtolower((string) preg_replace('/[^a-z0-9-]+/', '-', trim($raw)));
        $clean = trim($clean, '-');

        return $clean !== '' ? substr($clean, 0, 120) : 'item';
    }

    private function sanitizeHandle(string $raw): string
    {
        $clean = strtolower((string) preg_replace('/[^a-z0-9_-]+/', '-', trim($raw)));
        $clean = trim($clean, '-');

        return $clean !== '' ? substr($clean, 0, 96) : 'bx-item';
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
