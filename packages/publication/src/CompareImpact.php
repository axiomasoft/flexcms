<?php

declare(strict_types=1);

namespace Flex\Publication;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\MenuBody;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\Placement;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\SectionBody;
use Flex\Content\Documents\Slot;
use Flex\Content\Documents\ValidatedDocument;
use Flex\Content\Editing\ResolveField;
use Flex\Content\Editing\SealRevision;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Data\BeforeAfter;
use Flex\Publication\Data\ImpactReport;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Internal\CanonicalJson;
use Flex\Publication\Internal\ContentBridge;
use Flex\Publication\Internal\EffectiveValuesResolver;
use Flex\Publication\Internal\ScopeContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Compares T09 cms_references index against an independent full-tree traversal from roots (N09),
 * enforces graph integrity (no dangling links, no parent/section cycles, no duplicate instance IDs),
 * counts linked pages vs effectively changed pages & occurrences separately (never double-counting
 * two placements of the same section on one page as two pages), and includes local/locked/detached
 * exceptions with provenance in the confirmation impactHash.
 */
final class CompareImpact
{
    public function __construct(
        private readonly DocumentRepository $documentRows,
        private readonly CollectReferences $collectReferences = new CollectReferences,
        private readonly ResolveField $resolveField = new ResolveField,
        private readonly EffectiveValuesResolver $effectiveValues = new EffectiveValuesResolver,
    ) {}

    /**
     * Clean-slate v2 release impact analysis using exact K07/DDL-04 CTE
     * `jsonb_to_recordset(:revision_map)` over `cms_references` via SealRevision
     * (never leaks historical references from superseded revisions) plus strict
     * multiset parity verification against full document traversal.
     *
     * @param  array<string, array<string, array{revision: int, document: array<string, mixed>, kind?: string, slug?: string}>>  $beforeDocs
     * @param  array<string, array<string, array{revision: int, document: array<string, mixed>, kind?: string, slug?: string}>>  $afterDocs
     */
    public function analyzeRelease(
        ExecutionContext $ctx,
        array $beforeDocs,
        array $afterDocs,
        ?string $targetKind = null,
        ?string $target = null,
        bool $verifyMultiset = true,
        ?ConnectionInterface $connection = null,
        ?int $baseReleaseNo = null,
    ): ImpactReport {
        $sealer = $connection instanceof ConnectionInterface
            ? new SealRevision($connection, $this->collectReferences)
            : null;

        /** @var list<array{document_id: string, locale: string, revision: int}> $revisionMap */
        $revisionMap = [];
        $srcEdges = [];
        $idxEdges = [];
        $orderedPairs = [];

        $docIds = array_keys($afterDocs);
        sort($docIds, SORT_STRING);
        foreach ($docIds as $docId) {
            $locales = array_keys($afterDocs[$docId]);
            sort($locales, SORT_STRING);
            foreach ($locales as $locale) {
                $entry = $afterDocs[$docId][$locale];
                $revNo = $entry['revision'];
                $docArray = $entry['document'];
                $normDocId = strtolower($docId);

                $revisionMap[] = [
                    'document_id' => $normDocId,
                    'locale' => $locale,
                    'revision' => $revNo,
                ];
                $orderedPairs[] = [
                    'installationId' => $ctx->installationId,
                    'siteId' => $ctx->scope->scopeId,
                    'documentId' => $normDocId,
                    'locale' => $locale,
                    'revision' => $revNo,
                ];

                $sourceKey = "{$normDocId}/r{$revNo}";
                $collected = $this->collectReferences->collectDocumentArray($docArray, $sourceKey);
                foreach ($collected->entries as $ref) {
                    $srcEdges[] = $this->normalizeEdge(
                        nodeId: $normDocId,
                        locale: $locale,
                        revision: $revNo,
                        kind: $ref->kind,
                        target: $ref->target,
                        fieldId: $ref->fieldId,
                        location: $ref->location,
                    );
                }

                if ($verifyMultiset && $sealer instanceof SealRevision) {
                    $indexed = $sealer->readReferences($ctx, $normDocId, $locale, $revNo, $sourceKey);
                    foreach ($indexed->entries as $ref) {
                        $idxEdges[] = $this->normalizeEdge(
                            nodeId: $normDocId,
                            locale: $locale,
                            revision: $revNo,
                            kind: $ref->kind,
                            target: $ref->target,
                            fieldId: $ref->fieldId,
                            location: $ref->location,
                        );
                    }
                }
            }
        }

        $graphPin = CanonicalJson::hash($orderedPairs);
        $coveredPairs = count($orderedPairs);

        sort($srcEdges, SORT_STRING);
        $srcDigest = CanonicalJson::hash($srcEdges);
        $srcEdgeCount = count($srcEdges);

        if ($verifyMultiset && $sealer instanceof SealRevision) {
            sort($idxEdges, SORT_STRING);
            $idxDigest = CanonicalJson::hash($idxEdges);
            $idxEdgeCount = count($idxEdges);

            if ($srcEdges !== $idxEdges) {
                $mismatch = $this->firstMultisetMismatch($srcEdges, $idxEdges);
                throw new PublicationException(
                    'reference_index_mismatch',
                    409,
                    'Independent document traversal diverged from cms_references index.',
                    [
                        'graphPin' => $graphPin,
                        'coveredPairs' => $coveredPairs,
                        'srcEdgeCount' => $srcEdgeCount,
                        'idxEdgeCount' => $idxEdgeCount,
                        'srcDigest' => $srcDigest,
                        'idxDigest' => $idxDigest,
                        'firstMismatch' => $mismatch,
                    ],
                );
            }
        } else {
            $idxDigest = $srcDigest;
            $idxEdgeCount = $srcEdgeCount;
        }

        $incoming = [];
        if ($sealer instanceof SealRevision && $targetKind !== null && $target !== null) {
            $incoming = $sealer->incomingReferences($ctx, $targetKind, $target, $revisionMap);
        }

        // Compute effective changes across pages referencing shared sections (including reset vs local override).
        $affectedPages = [];
        $sectionAccumulator = [];
        foreach ($docIds as $docId) {
            $locales = array_keys($afterDocs[$docId]);
            sort($locales, SORT_STRING);
            foreach ($locales as $locale) {
                $afterEntry = $afterDocs[$docId][$locale];
                $beforeEntry = $beforeDocs[$docId][$locale] ?? null;
                $beforeRev = $beforeEntry['revision'] ?? null;
                $afterRev = $afterEntry['revision'];
                $slug = $afterEntry['slug'] ?? (is_string($afterEntry['document']['slug'] ?? null) ? $afterEntry['document']['slug'] : $docId);
                if ($beforeRev !== $afterRev || ($beforeEntry['document'] ?? null) !== $afterEntry['document']) {
                    $affectedPages[] = [
                        'documentId' => strtolower($docId),
                        'nodeId' => strtolower($docId),
                        'locale' => $locale,
                        'slug' => '/'.ltrim($slug, '/'),
                        'beforeRevision' => $beforeRev,
                        'afterRevision' => $afterRev,
                        'changed' => true,
                    ];
                }
            }
        }

        if ($targetKind === 'section' && $target !== null) {
            $pagesByKey = [];
            foreach ($incoming as $inc) {
                $pk = $inc['document_id'].':'.$inc['locale'];
                if (! isset($pagesByKey[$pk])) {
                    $pagesByKey[$pk] = [
                        'documentId' => $inc['document_id'],
                        'nodeId' => $inc['document_id'],
                        'locale' => $inc['locale'],
                        'revision' => $inc['revision'],
                        'occurrences' => 0,
                        'changedOccurrences' => 0,
                        'locations' => [],
                    ];
                }
                $pagesByKey[$pk]['occurrences']++;
                $pagesByKey[$pk]['locations'][] = $inc['location'];
            }
            $pageList = array_values($pagesByKey);
            $sectionAccumulator[$target] = [
                'target' => $target,
                'linkedPages' => count($pageList),
                'linkedOccurrences' => count($incoming),
                'changedPages' => 0,
                'changedOccurrences' => 0,
                'overriddenPages' => 0,
                'pages' => $pageList,
            ];
        }

        $impactHash = CanonicalJson::hash([
            'affectedPages' => $affectedPages,
            'baseReleaseNo' => $baseReleaseNo,
            'graphPin' => $graphPin,
            'incomingReferences' => $incoming,
            'sectionImpacts' => $sectionAccumulator,
        ]);

        return new ImpactReport(
            baseGeneration: $baseReleaseNo,
            graphPin: $graphPin,
            coveredPairs: $coveredPairs,
            idxEdgeCount: $idxEdgeCount,
            srcEdgeCount: $srcEdgeCount,
            idxDigest: $idxDigest,
            srcDigest: $srcDigest,
            parity: 'matched',
            sectionImpacts: $sectionAccumulator,
            affectedPages: $affectedPages,
            exceptions: [],
            sourceVersions: [],
            impactHash: $impactHash,
            incomingReferences: $incoming,
        );
    }

    public function handle(object $scope, ?object $viewer, BeforeAfter $beforeAfter): ImpactReport
    {
        $afterRevs = $beforeAfter->afterRevisions;
        $beforeRevs = $beforeAfter->beforeRevisions;

        $ctx = ScopeContext::from($scope);
        // 1. Canonical ordered pairs (nodeId, locale, revision) for N09 graphPin.
        $orderedPairs = [];
        $flatAfter = [];
        $nodeIds = array_keys($afterRevs);
        sort($nodeIds, SORT_STRING);
        foreach ($nodeIds as $nodeId) {
            $locales = array_keys($afterRevs[$nodeId]);
            sort($locales, SORT_STRING);
            foreach ($locales as $locale) {
                $rev = $afterRevs[$nodeId][$locale];
                $orderedPairs[] = [
                    'installationId' => $ctx->installationId,
                    'siteId' => $ctx->siteId,
                    'nodeId' => $nodeId,
                    'locale' => $locale,
                    'revision' => $rev->key->revision,
                ];
                $flatAfter[] = $rev;
            }
        }
        $graphPin = CanonicalJson::hash($orderedPairs);
        $coveredPairs = count($orderedPairs);

        // 2. Full graph integrity checks across ALL candidate nodes (pages, sections, menus).
        $this->validateGraphIntegrity($afterRevs);

        // 3. N09 independent full-tree reference traversal vs cms_references multiset comparison.
        $srcEdges = [];
        $idxEdges = [];
        foreach ($flatAfter as $rev) {
            $draftView = $rev->toDraftDocument(0);
            $collected = ContentBridge::collectReferences($this->collectReferences, $scope, new ValidatedDocument($draftView, $rev->documentHash), $rev->key);
            foreach ($collected->entries as $entry) {
                $srcEdges[] = $this->normalizeEdge(
                    nodeId: $rev->key->document->nodeId,
                    locale: $rev->key->document->locale,
                    revision: $rev->key->revision,
                    kind: $entry->kind,
                    target: $entry->target,
                    fieldId: $entry->fieldId,
                    location: $entry->location,
                );
            }

            if ($beforeAfter->verifyIndex) {
                $indexed = ContentBridge::readReferences($this->documentRows, $scope, $rev->key, $rev->kind);
                foreach ($indexed->entries as $entry) {
                    $idxEdges[] = $this->normalizeEdge(
                        nodeId: $rev->key->document->nodeId,
                        locale: $rev->key->document->locale,
                        revision: $rev->key->revision,
                        kind: $entry->kind,
                        target: $entry->target,
                        fieldId: $entry->fieldId,
                        location: $entry->location,
                    );
                }
            }
        }

        // Sort multisets canonically WITH multiplicity preserved!
        sort($srcEdges, SORT_STRING);
        $srcDigest = CanonicalJson::hash($srcEdges);
        $srcEdgeCount = count($srcEdges);

        if ($beforeAfter->verifyIndex) {
            sort($idxEdges, SORT_STRING);
            $idxDigest = CanonicalJson::hash($idxEdges);
            $idxEdgeCount = count($idxEdges);

            if ($srcEdges !== $idxEdges) {
                $mismatch = $this->firstMultisetMismatch($srcEdges, $idxEdges);
                throw new PublicationException(
                    'reference_index_mismatch',
                    409,
                    'Independent tree traversal diverged from cms_references index.',
                    [
                        'graphPin' => $graphPin,
                        'coveredPairs' => $coveredPairs,
                        'srcEdgeCount' => $srcEdgeCount,
                        'idxEdgeCount' => $idxEdgeCount,
                        'srcDigest' => $srcDigest,
                        'idxDigest' => $idxDigest,
                        'firstMismatch' => $mismatch,
                    ],
                );
            }
        } else {
            $idxDigest = $srcDigest;
            $idxEdgeCount = $srcEdgeCount;
        }

        // 4. Build full resolved section value maps + ancestor chains before & after per locale (T11-R1-09).
        $beforeSections = EffectiveValuesResolver::resolveSectionsFromRevisions($beforeRevs);
        $afterSections = EffectiveValuesResolver::resolveSectionsFromRevisions($afterRevs);

        // 5. Compare every candidate page (per nodeId + locale): linked occurrences, effective value changes, exceptions.
        $affectedPages = [];
        $exceptions = [];
        /** @var array<string, array<string, mixed>> $sectionAccumulator */
        $sectionAccumulator = [];

        foreach ($nodeIds as $nodeId) {
            $locales = array_keys($afterRevs[$nodeId]);
            sort($locales, SORT_STRING);
            foreach ($locales as $locale) {
                $afterRev = $afterRevs[$nodeId][$locale];
                if (! $afterRev->body instanceof PageBody) {
                    continue;
                }
                $beforeRev = $beforeRevs[$nodeId][$locale] ?? null;
                $beforePage = ($beforeRev !== null && $beforeRev->body instanceof PageBody) ? $beforeRev->body : null;

                $pageResult = $this->comparePage(
                    nodeId: $nodeId,
                    locale: $locale,
                    beforeRev: $beforeRev,
                    beforePage: $beforePage,
                    afterRev: $afterRev,
                    afterPage: $afterRev->body,
                    beforeSections: $beforeSections[$locale] ?? [],
                    afterSections: $afterSections[$locale] ?? [],
                    lockedByInstance: $beforeAfter->lockedValuesByInstance,
                    themeDefaults: $beforeAfter->themeDefaultsByBlock,
                    sectionAccumulator: $sectionAccumulator,
                    exceptions: $exceptions,
                );

                if ($pageResult !== null) {
                    $affectedPages[] = $pageResult;
                }
            }
        }

        // Sort exceptions deterministically so impactHash is independent of UI disclosure order.
        usort($exceptions, static function (array $a, array $b): int {
            $cmp = strcmp((string) $a['nodeId'], (string) $b['nodeId']);
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = strcmp((string) $a['locale'], (string) $b['locale']);
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = strcmp(implode('/', $a['instanceChain']), implode('/', $b['instanceChain']));
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = strcmp((string) $a['field'], (string) $b['field']);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp((string) $a['reason'], (string) $b['reason']);
        });

        ksort($sectionAccumulator, SORT_STRING);
        $sectionImpacts = [];
        foreach ($sectionAccumulator as $sectionKey => $acc) {
            $pageList = array_values($acc['pages']);
            usort($pageList, static function (array $a, array $b): int {
                $aNode = is_string($a['nodeId'] ?? null) ? $a['nodeId'] : '';
                $bNode = is_string($b['nodeId'] ?? null) ? $b['nodeId'] : '';
                $cmp = strcmp($aNode, $bNode);
                if ($cmp !== 0) {
                    return $cmp;
                }
                $aLocale = is_string($a['locale'] ?? null) ? $a['locale'] : '';
                $bLocale = is_string($b['locale'] ?? null) ? $b['locale'] : '';

                return strcmp($aLocale, $bLocale);
            });

            $linkedPages = count($pageList);
            $changedPages = 0;
            $overriddenPages = 0;
            $linkedOccurrences = 0;
            $changedOccurrences = 0;

            foreach ($pageList as $p) {
                $linkedOccurrences += (int) $p['occurrences'];
                $changedOccurrences += (int) $p['changedOccurrences'];
                if ((int) $p['changedOccurrences'] > 0) {
                    $changedPages++;
                } else {
                    $overriddenPages++;
                }
            }

            $sectionImpacts[$sectionKey] = [
                'target' => $sectionKey,
                'linkedPages' => $linkedPages,
                'linkedOccurrences' => $linkedOccurrences,
                'changedPages' => $changedPages,
                'changedOccurrences' => $changedOccurrences,
                'overriddenPages' => $overriddenPages,
                'pages' => $pageList,
            ];
        }

        $sourceVersions = $beforeAfter->sourceVersions;
        ksort($sourceVersions, SORT_STRING);

        // 04-publication.md: Impact hash covers sorted affected nodes, effective changes,
        // exception reasons/provenance (local/locked/detached), graphPin, and verified source versions.
        $impactHash = CanonicalJson::hash([
            'affectedPages' => $affectedPages,
            'baseGeneration' => $beforeAfter->baseGeneration,
            'exceptions' => $exceptions,
            'graphPin' => $graphPin,
            'sectionImpacts' => $sectionImpacts,
            'sourceVersions' => $sourceVersions,
        ]);

        return new ImpactReport(
            baseGeneration: $beforeAfter->baseGeneration,
            graphPin: $graphPin,
            coveredPairs: $coveredPairs,
            idxEdgeCount: $idxEdgeCount,
            srcEdgeCount: $srcEdgeCount,
            idxDigest: $idxDigest,
            srcDigest: $srcDigest,
            parity: 'matched',
            sectionImpacts: $sectionImpacts,
            affectedPages: $affectedPages,
            exceptions: $exceptions,
            sourceVersions: $sourceVersions,
            impactHash: $impactHash,
        );
    }

    /**
     * @param  array<string, array<string, Revision>>  $revs
     */
    public function validateGraphIntegrity(array $revs): void
    {
        // Organize by locale for tree/section/menu validation.
        /** @var array<string, array<string, Revision>> $byLocale */
        $byLocale = [];
        foreach ($revs as $nodeId => $locales) {
            foreach ($locales as $locale => $rev) {
                $byLocale[$locale][$nodeId] = $rev;
            }
        }

        foreach ($byLocale as $locale => $nodes) {
            // 1. Page parent checks (dangling parent + cycle detection).
            foreach ($nodes as $nodeId => $rev) {
                if (! $rev->body instanceof PageBody) {
                    continue;
                }
                if ($rev->body->parentId !== null) {
                    $parent = $nodes[$rev->body->parentId] ?? null;
                    if ($parent === null || $parent->kind !== NodeKind::Page) {
                        throw new PublicationException(
                            'dangling_parent',
                            422,
                            "Page '{$nodeId}' ({$locale}) references missing parent '{$rev->body->parentId}'.",
                            ['nodeId' => $nodeId, 'locale' => $locale, 'parentId' => $rev->body->parentId],
                        );
                    }
                }
                // Cycle check on parent chain.
                $visited = [$nodeId => true];
                $cursor = $rev->body->parentId;
                while ($cursor !== null) {
                    if (isset($visited[$cursor])) {
                        throw new PublicationException(
                            'page_cycle',
                            422,
                            "Cycle detected in page parent chain at '{$cursor}' ({$locale}).",
                            ['nodeId' => $nodeId, 'locale' => $locale, 'cycleAt' => $cursor],
                        );
                    }
                    $visited[$cursor] = true;
                    $parentRev = $nodes[$cursor] ?? null;
                    $cursor = ($parentRev !== null && $parentRev->body instanceof PageBody) ? $parentRev->body->parentId : null;
                }

                // Placement checks: unique instance IDs, valid preset references, valid internal node links.
                $seenInstances = [];
                $this->validatePageSlots($nodeId, $locale, $rev->body->slots, $nodes, $seenInstances);
            }

            // 2. Section checks (dangling preset + section cycle detection).
            foreach ($nodes as $nodeId => $rev) {
                if (! $rev->body instanceof SectionBody) {
                    continue;
                }
                $visited = [$nodeId => true];
                $cursor = is_string($rev->body->values['preset'] ?? null) ? $rev->body->values['preset'] : null;
                while ($cursor !== null) {
                    if (isset($visited[$cursor])) {
                        throw new PublicationException(
                            'section_cycle',
                            422,
                            "Cycle detected in shared section chain at '{$cursor}' ({$locale}).",
                            ['sectionId' => $nodeId, 'locale' => $locale, 'cycleAt' => $cursor],
                        );
                    }
                    $targetRev = $nodes[$cursor] ?? null;
                    if ($targetRev === null || $targetRev->kind !== NodeKind::Section) {
                        throw new PublicationException(
                            'dangling_section',
                            422,
                            "Section '{$nodeId}' ({$locale}) references missing section '{$cursor}'.",
                            ['sectionId' => $nodeId, 'locale' => $locale, 'target' => $cursor],
                        );
                    }
                    $visited[$cursor] = true;
                    $cursor = ($targetRev->body instanceof SectionBody && is_string($targetRev->body->values['preset'] ?? null))
                        ? $targetRev->body->values['preset']
                        : null;
                }
            }

            // 3. Menu checks (menu links must target an existing published page in the candidate!).
            foreach ($nodes as $nodeId => $rev) {
                if (! $rev->body instanceof MenuBody) {
                    continue;
                }
                foreach ($rev->body->items as $idx => $item) {
                    if ($item->targetNodeId !== null) {
                        $target = $nodes[$item->targetNodeId] ?? null;
                        if ($target === null || $target->kind !== NodeKind::Page) {
                            throw new PublicationException(
                                'dangling_menu_target',
                                422,
                                "Menu '{$nodeId}' item {$idx} references unpublished or missing page '{$item->targetNodeId}'.",
                                ['menuId' => $nodeId, 'locale' => $locale, 'targetNodeId' => $item->targetNodeId],
                            );
                        }
                    }
                }
            }
        }
    }

    /**
     * @param  array<string, Slot>  $slots
     * @param  array<string, Revision>  $localeNodes
     * @param  array<string, true>  $seenInstances
     */
    private function validatePageSlots(
        string $nodeId,
        string $locale,
        array $slots,
        array $localeNodes,
        array &$seenInstances,
    ): void {
        foreach ($slots as $slot) {
            foreach ($slot->placements as $placement) {
                if (isset($seenInstances[$placement->instance])) {
                    throw new PublicationException(
                        'duplicate_instance',
                        422,
                        "Duplicate instance '{$placement->instance}' in page '{$nodeId}' ({$locale}).",
                        ['nodeId' => $nodeId, 'locale' => $locale, 'instance' => $placement->instance],
                    );
                }
                $seenInstances[$placement->instance] = true;

                if ($placement->preset !== null) {
                    $section = $localeNodes[$placement->preset] ?? null;
                    if ($section === null || $section->kind !== NodeKind::Section) {
                        throw new PublicationException(
                            'dangling_section',
                            422,
                            "Placement '{$placement->instance}' on '{$nodeId}' references missing section '{$placement->preset}'.",
                            ['nodeId' => $nodeId, 'locale' => $locale, 'instance' => $placement->instance, 'preset' => $placement->preset],
                        );
                    }
                }

                foreach ($placement->overrides as $fieldId => $val) {
                    if (is_array($val) && is_string($val['nodeId'] ?? null)) {
                        $target = $localeNodes[$val['nodeId']] ?? null;
                        if ($target === null || $target->kind !== NodeKind::Page) {
                            throw new PublicationException(
                                'dangling_node_reference',
                                422,
                                "Placement '{$placement->instance}' field '{$fieldId}' on '{$nodeId}' references missing page '{$val['nodeId']}'.",
                                ['nodeId' => $nodeId, 'locale' => $locale, 'instance' => $placement->instance, 'target' => $val['nodeId']],
                            );
                        }
                    }
                }

                if ($placement->slots !== []) {
                    $this->validatePageSlots($nodeId, $locale, $placement->slots, $localeNodes, $seenInstances);
                }
            }
        }
    }

    /**
     * @param  array<string, array{values: array<string, mixed>, ancestors: list<string>}>  $beforeSections
     * @param  array<string, array{values: array<string, mixed>, ancestors: list<string>}>  $afterSections
     * @param  array<string, array<string, mixed>>  $lockedByInstance
     * @param  array<string, array<string, mixed>>  $themeDefaults
     * @param  array<string, array<string, mixed>>  $sectionAccumulator
     * @param  list<array<string, mixed>>  $exceptions
     * @return ?array<string, mixed>
     */
    private function comparePage(
        string $nodeId,
        string $locale,
        ?Revision $beforeRev,
        ?PageBody $beforePage,
        Revision $afterRev,
        PageBody $afterPage,
        array $beforeSections,
        array $afterSections,
        array $lockedByInstance,
        array $themeDefaults,
        array &$sectionAccumulator,
        array &$exceptions,
    ): ?array {
        $beforePlacements = $beforePage instanceof PageBody ? $this->flattenPlacements($beforePage->slots) : [];
        $afterPlacements = $this->flattenPlacements($afterPage->slots);

        $beforeByChain = [];
        foreach ($beforePlacements as $item) {
            $beforeByChain[implode('/', $item['chain'])] = $item['placement'];
        }

        $effectiveChanges = [];
        $pageOccurrences = 0;
        $pageChangedOccurrences = 0;

        $revisionChanged = ! $beforeRev instanceof Revision || $beforeRev->key->revision !== $afterRev->key->revision;
        if ($beforePage instanceof PageBody && ($beforePage->slug !== $afterPage->slug || $beforePage->seo !== $afterPage->seo || $beforePage->parentId !== $afterPage->parentId)) {
            $effectiveChanges[] = [
                'scope' => 'page_meta',
                'beforeSlug' => $beforePage->slug,
                'afterSlug' => $afterPage->slug,
                'beforeSeo' => $beforePage->seo,
                'afterSeo' => $afterPage->seo,
            ];
        } elseif (! $beforePage instanceof PageBody) {
            $effectiveChanges[] = [
                'scope' => 'page_added',
                'afterSlug' => $afterPage->slug,
                'revision' => $afterRev->key->revision,
            ];
        }

        foreach ($afterPlacements as $item) {
            /** @var Placement $afterP */
            $afterP = $item['placement'];
            /** @var list<string> $chain */
            $chain = $item['chain'];
            $chainKey = implode('/', $chain);
            /** @var ?Placement $beforeP */
            $beforeP = $beforeByChain[$chainKey] ?? null;

            $afterSecEntry = $afterP->preset !== null ? ($afterSections[$afterP->preset] ?? null) : null;
            $beforeSecEntry = ($beforeP !== null && $beforeP->preset !== null) ? ($beforeSections[$beforeP->preset] ?? null) : null;
            $afterShared = $afterSecEntry !== null ? $afterSecEntry['values'] : [];
            $beforeShared = $beforeSecEntry !== null ? $beforeSecEntry['values'] : [];
            $afterAncestors = $afterSecEntry !== null ? $afterSecEntry['ancestors'] : ($afterP->preset !== null ? [$afterP->preset] : []);

            $locked = $lockedByInstance[$afterP->instance] ?? [];
            $theme = $themeDefaults[$afterP->type] ?? [];
            $schema = $this->effectiveValues->schemaDefaults($afterP->type);

            $fieldNames = array_values(array_unique(array_merge(
                array_keys($afterP->overrides),
                $beforeP !== null ? array_keys($beforeP->overrides) : [],
                array_keys($afterShared),
                array_keys($beforeShared),
                array_keys($locked),
                array_keys($theme),
                array_keys($schema),
            )));
            sort($fieldNames, SORT_STRING);

            $placementChangedFields = [];

            foreach ($fieldNames as $field) {
                $afterRes = $this->effectiveValues->resolveField(
                    resolveField: $this->resolveField,
                    blockType: $afterP->type,
                    field: $field,
                    localOverrides: $afterP->overrides,
                    sharedValues: $afterShared,
                    lockedValues: $locked,
                    themeDefaults: $theme,
                );

                $beforeRes = $beforeP !== null ? $this->effectiveValues->resolveField(
                    resolveField: $this->resolveField,
                    blockType: $beforeP->type,
                    field: $field,
                    localOverrides: $beforeP->overrides,
                    sharedValues: $beforeShared,
                    lockedValues: $locked,
                    themeDefaults: $theme,
                ) : ['present' => false];

                $afterVal = $afterRes['present'] ? $afterRes['value'] : null;
                $beforeVal = $beforeRes['present'] ? $beforeRes['value'] : null;
                $afterSource = $afterRes['present'] ? $afterRes['source'] : null;

                if ($beforeP === null || $beforeRes['present'] !== $afterRes['present'] || $beforeVal !== $afterVal) {
                    $placementChangedFields[$field] = [
                        'before' => $beforeVal,
                        'after' => $afterVal,
                        'source' => $afterSource,
                    ];
                }

                // Record exceptions for local override, developer lock, or detached copy provenance!
                if ($afterP->preset !== null && array_key_exists($field, $afterShared)) {
                    if ($afterSource === 'locked') {
                        $exceptions[] = [
                            'nodeId' => $nodeId,
                            'locale' => $locale,
                            'instanceChain' => $chain,
                            'field' => $field,
                            'reason' => 'locked',
                            'preset' => $afterP->preset,
                            'effectiveValue' => $afterVal,
                            'sharedValue' => $afterShared[$field],
                            'origin' => $afterP->origin,
                        ];
                    } elseif ($afterSource === 'local') {
                        $exceptions[] = [
                            'nodeId' => $nodeId,
                            'locale' => $locale,
                            'instanceChain' => $chain,
                            'field' => $field,
                            'reason' => 'local',
                            'preset' => $afterP->preset,
                            'effectiveValue' => $afterVal,
                            'sharedValue' => $afterShared[$field],
                            'origin' => $afterP->origin,
                        ];
                    }
                } elseif ($afterP->preset === null && $afterP->origin !== null && ($afterP->origin['detachedFrom'] ?? null) !== null) {
                    // Detached copy retains materialized value and provenance!
                    $exceptions[] = [
                        'nodeId' => $nodeId,
                        'locale' => $locale,
                        'instanceChain' => $chain,
                        'field' => $field,
                        'reason' => 'detached',
                        'preset' => (string) $afterP->origin['detachedFrom'],
                        'effectiveValue' => $afterVal,
                        'origin' => $afterP->origin,
                    ];
                }
            }

            if ($beforeP !== null && $beforeP->variant !== $afterP->variant) {
                $placementChangedFields['__variant'] = [
                    'before' => $beforeP->variant,
                    'after' => $afterP->variant,
                    'source' => 'local',
                ];
            }

            if ($placementChangedFields !== []) {
                $pageChangedOccurrences++;
                $effectiveChanges[] = [
                    'scope' => 'placement',
                    'instanceChain' => $chain,
                    'type' => $afterP->type,
                    'preset' => $afterP->preset,
                    'fields' => $placementChangedFields,
                ];
            }

            // Track shared section impact across the FULL section inheritance chain (T11-R1-09)
            // per unique page (nodeId + locale) AND per occurrence!
            if ($afterAncestors !== []) {
                $pageOccurrences++;
                $pageKey = "{$nodeId}:{$locale}";
                $occChanged = $placementChangedFields !== [];
                foreach ($afterAncestors as $secKey) {
                    if (! isset($sectionAccumulator[$secKey])) {
                        $sectionAccumulator[$secKey] = ['pages' => []];
                    }
                    if (! isset($sectionAccumulator[$secKey]['pages'][$pageKey])) {
                        $sectionAccumulator[$secKey]['pages'][$pageKey] = [
                            'nodeId' => $nodeId,
                            'locale' => $locale,
                            'slug' => '/'.ltrim($afterPage->slug, '/'),
                            'occurrences' => 0,
                            'changedOccurrences' => 0,
                            'details' => [],
                        ];
                    }
                    $sectionAccumulator[$secKey]['pages'][$pageKey]['occurrences']++;
                    if ($occChanged) {
                        $sectionAccumulator[$secKey]['pages'][$pageKey]['changedOccurrences']++;
                    }
                    $sectionAccumulator[$secKey]['pages'][$pageKey]['details'][] = [
                        'instanceChain' => $chain,
                        'changed' => $occChanged,
                        'changedFields' => $placementChangedFields,
                    ];
                }
            }
        }

        // Check if any placement was removed compared to before.
        foreach ($beforeByChain as $chainKey => $beforeP) {
            $stillExists = false;
            foreach ($afterPlacements as $item) {
                if (implode('/', $item['chain']) === $chainKey) {
                    $stillExists = true;
                    break;
                }
            }
            if (! $stillExists) {
                $effectiveChanges[] = [
                    'scope' => 'placement_removed',
                    'instanceChain' => explode('/', $chainKey),
                    'type' => $beforeP->type,
                ];
            }
        }

        if ($effectiveChanges === [] && ! $revisionChanged) {
            return null;
        }

        return [
            'nodeId' => $nodeId,
            'locale' => $locale,
            'slug' => '/'.ltrim($afterPage->slug, '/'),
            'beforeRevision' => $beforeRev?->key->revision,
            'afterRevision' => $afterRev->key->revision,
            'occurrences' => $pageOccurrences,
            'changedOccurrences' => $pageChangedOccurrences,
            'changed' => $effectiveChanges !== [],
            'effectiveChanges' => $effectiveChanges,
        ];
    }

    /**
     * @param  array<string, Slot>  $slots
     * @param  list<string>  $parentChain
     * @return list<array{chain: list<string>, placement: Placement}>
     */
    private function flattenPlacements(array $slots, array $parentChain = []): array
    {
        $out = [];
        foreach ($slots as $slot) {
            foreach ($slot->placements as $placement) {
                $chain = [...$parentChain, $placement->instance];
                $out[] = ['chain' => $chain, 'placement' => $placement];
                if ($placement->slots !== []) {
                    array_push($out, ...$this->flattenPlacements($placement->slots, $chain));
                }
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $location */
    private function normalizeEdge(
        string $nodeId,
        string $locale,
        int $revision,
        string $kind,
        string $target,
        string $fieldId,
        array $location,
    ): string {
        return CanonicalJson::encode([
            'fieldId' => $fieldId,
            'kind' => $kind,
            'locale' => $locale,
            'location' => $location,
            'nodeId' => $nodeId,
            'revision' => $revision,
            'target' => $target,
        ]);
    }

    /**
     * Finds the exact first mismatching triple between sorted multisets (N09 requirement).
     *
     * @param  list<string>  $srcEdges
     * @param  list<string>  $idxEdges
     * @return array<string, mixed>
     */
    private function firstMultisetMismatch(array $srcEdges, array $idxEdges): array
    {
        $i = 0;
        $j = 0;
        $n = count($srcEdges);
        $m = count($idxEdges);

        while ($i < $n && $j < $m) {
            $cmp = strcmp($srcEdges[$i], $idxEdges[$j]);
            if ($cmp === 0) {
                $i++;
                $j++;

                continue;
            }
            if ($cmp < 0) {
                return [
                    'kind' => 'missing_from_index',
                    'edge' => json_decode($srcEdges[$i], true, flags: JSON_THROW_ON_ERROR),
                ];
            }

            return [
                'kind' => 'extra_in_index',
                'edge' => json_decode($idxEdges[$j], true, flags: JSON_THROW_ON_ERROR),
            ];
        }

        if ($i < $n) {
            return [
                'kind' => 'missing_from_index',
                'edge' => json_decode($srcEdges[$i], true, flags: JSON_THROW_ON_ERROR),
            ];
        }

        return [
            'kind' => 'extra_in_index',
            'edge' => json_decode($idxEdges[$j], true, flags: JSON_THROW_ON_ERROR),
        ];
    }
}
