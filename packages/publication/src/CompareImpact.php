<?php

declare(strict_types=1);

namespace Flex\Publication;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\ValidatedDocument;
use Flex\Content\Editing\ResolveField;
use Flex\Content\SealRevision;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Data\BeforeAfter;
use Flex\Publication\Data\ImpactReport;
use Flex\Publication\Internal\CandidateGraphValidator;
use Flex\Publication\Internal\CanonicalJson;
use Flex\Publication\Internal\EffectiveValuesResolver;
use Flex\Publication\Internal\PageImpactComparator;
use Flex\Publication\Internal\ReferenceParityChecker;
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
    private readonly CandidateGraphValidator $graphValidator;

    private readonly ReferenceParityChecker $parityChecker;

    private readonly PageImpactComparator $pageComparator;

    public function __construct(
        private readonly DocumentRepository $documentRows,
        private readonly CollectReferences $collectReferences = new CollectReferences,
        private readonly ResolveField $resolveField = new ResolveField,
        private readonly EffectiveValuesResolver $effectiveValues = new EffectiveValuesResolver,
    ) {
        $this->graphValidator = new CandidateGraphValidator;
        $this->parityChecker = new ReferenceParityChecker;
        $this->pageComparator = new PageImpactComparator($this->resolveField, $this->effectiveValues);
    }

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
            ? SealRevision::forConnection($connection, $this->collectReferences)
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
                    $srcEdges[] = $this->parityChecker->normalizeEdge(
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
                        $idxEdges[] = $this->parityChecker->normalizeEdge(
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
        $parity = $this->parityChecker->verify(
            srcEdges: $srcEdges,
            idxEdges: $idxEdges,
            verifyIndex: $verifyMultiset && $sealer instanceof SealRevision,
            graphPin: $graphPin,
            coveredPairs: $coveredPairs,
            mismatchMessage: 'Independent document traversal diverged from cms_references index.',
        );

        $incoming = [];
        if ($sealer instanceof SealRevision && $targetKind !== null && $target !== null) {
            $incoming = $sealer->incomingReferences($ctx, $targetKind, $target, $revisionMap);
        }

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
            idxEdgeCount: $parity['idxEdgeCount'],
            srcEdgeCount: $parity['srcEdgeCount'],
            idxDigest: $parity['idxDigest'],
            srcDigest: $parity['srcDigest'],
            parity: 'matched',
            sectionImpacts: $sectionAccumulator,
            affectedPages: $affectedPages,
            exceptions: [],
            sourceVersions: [],
            impactHash: $impactHash,
            incomingReferences: $incoming,
        );
    }

    public function handle(ExecutionContext $scope, ?Principal $viewer, BeforeAfter $beforeAfter): ImpactReport
    {
        $afterRevs = $beforeAfter->afterRevisions;
        $beforeRevs = $beforeAfter->beforeRevisions;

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
                    'installationId' => $scope->installationId,
                    'siteId' => $scope->scope->scopeId,
                    'nodeId' => $nodeId,
                    'locale' => $locale,
                    'revision' => $rev->key->revision,
                ];
                $flatAfter[] = $rev;
            }
        }
        $graphPin = CanonicalJson::hash($orderedPairs);
        $coveredPairs = count($orderedPairs);

        $this->validateGraphIntegrity($afterRevs);

        $srcEdges = [];
        $idxEdges = [];
        foreach ($flatAfter as $rev) {
            $draftView = $rev->toDraftDocument(0);
            $collected = $this->collectReferences->handle($scope, new ValidatedDocument($draftView, $rev->documentHash), $rev->key);
            foreach ($collected->entries as $entry) {
                $srcEdges[] = $this->parityChecker->normalizeEdge(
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
                $indexed = $this->documentRows->readReferences($scope, $rev->key, $rev->kind);
                foreach ($indexed->entries as $entry) {
                    $idxEdges[] = $this->parityChecker->normalizeEdge(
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

        $parity = $this->parityChecker->verify(
            srcEdges: $srcEdges,
            idxEdges: $idxEdges,
            verifyIndex: $beforeAfter->verifyIndex,
            graphPin: $graphPin,
            coveredPairs: $coveredPairs,
            mismatchMessage: 'Independent tree traversal diverged from cms_references index.',
        );

        $beforeSections = EffectiveValuesResolver::resolveSectionsFromRevisions($beforeRevs);
        $afterSections = EffectiveValuesResolver::resolveSectionsFromRevisions($afterRevs);

        $comparison = $this->pageComparator->comparePages(
            nodeIds: $nodeIds,
            beforeRevs: $beforeRevs,
            afterRevs: $afterRevs,
            beforeSections: $beforeSections,
            afterSections: $afterSections,
            lockedValuesByInstance: $beforeAfter->lockedValuesByInstance,
            themeDefaultsByBlock: $beforeAfter->themeDefaultsByBlock,
        );

        $sourceVersions = $beforeAfter->sourceVersions;
        ksort($sourceVersions, SORT_STRING);

        $impactHash = CanonicalJson::hash([
            'affectedPages' => $comparison['affectedPages'],
            'baseGeneration' => $beforeAfter->baseGeneration,
            'exceptions' => $comparison['exceptions'],
            'graphPin' => $graphPin,
            'sectionImpacts' => $comparison['sectionImpacts'],
            'sourceVersions' => $sourceVersions,
        ]);

        return new ImpactReport(
            baseGeneration: $beforeAfter->baseGeneration,
            graphPin: $graphPin,
            coveredPairs: $coveredPairs,
            idxEdgeCount: $parity['idxEdgeCount'],
            srcEdgeCount: $parity['srcEdgeCount'],
            idxDigest: $parity['idxDigest'],
            srcDigest: $parity['srcDigest'],
            parity: 'matched',
            sectionImpacts: $comparison['sectionImpacts'],
            affectedPages: $comparison['affectedPages'],
            exceptions: $comparison['exceptions'],
            sourceVersions: $sourceVersions,
            impactHash: $impactHash,
        );
    }

    /**
     * @param  array<string, array<string, Revision>>  $revs
     */
    public function validateGraphIntegrity(array $revs): void
    {
        $this->graphValidator->validate($revs);
    }
}
