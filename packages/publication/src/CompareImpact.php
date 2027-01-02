<?php

declare(strict_types=1);

namespace Flex\Publication;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\ValidatedDocument;
use Flex\Content\Editing\ResolveField;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Data\BeforeAfter;
use Flex\Publication\Data\ImpactReport;
use Flex\Publication\Internal\CandidateGraphValidator;
use Flex\Publication\Internal\CanonicalJson;
use Flex\Publication\Internal\DocumentNames;
use Flex\Publication\Internal\EffectiveValuesResolver;
use Flex\Publication\Internal\PageImpactComparator;
use Flex\Publication\Internal\ReferenceParityChecker;

/**
 * Compares T09 cms_references index against an independent full-tree traversal from roots (N09),
 * enforces graph integrity (no dangling links, no parent/section cycles, no duplicate instance IDs),
 * counts linked pages vs effectively changed pages & occurrences separately (never double-counting
 * two placements of the same section on one page as two pages), and includes local/locked/detached
 * exceptions with provenance in the confirmation impactHash.
 */
final readonly class CompareImpact
{
    private CandidateGraphValidator $graphValidator;

    private ReferenceParityChecker $parityChecker;

    private PageImpactComparator $pageComparator;

    public function __construct(
        private DocumentRepository $documentRows,
        private CollectReferences $collectReferences = new CollectReferences,
        private ResolveField $resolveField = new ResolveField,
        private EffectiveValuesResolver $effectiveValues = new EffectiveValuesResolver,
    ) {
        $this->graphValidator = new CandidateGraphValidator;
        $this->parityChecker = new ReferenceParityChecker;
        $this->pageComparator = new PageImpactComparator($this->resolveField, $this->effectiveValues);
    }

    public function handle(ExecutionContext $scope, ?Principal $viewer, BeforeAfter $beforeAfter): ImpactReport
    {
        $afterRevs = $beforeAfter->afterRevisions;
        $beforeRevs = $beforeAfter->beforeRevisions;

        $orderedPairs = [];
        $flatAfter = [];
        $nodeIds = array_map(strval(...), array_keys($afterRevs));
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

        $afterAliases = DocumentNames::referenceAliases($this->documentRows, $scope, $afterRevs);
        $this->validateGraphIntegrity($afterRevs, $afterAliases);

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
        }

        if ($beforeAfter->verifyIndex) {
            $numbers = array_map(static fn (array $locales): array => array_map(
                static fn (Revision $revision): int => $revision->key->revision, $locales,
            ), $afterRevs);
            foreach ($this->documentRows->readReferences($scope, $numbers) as $nodeId => $locales) {
                foreach ($locales as $locale => $references) {
                    $key = $afterRevs[$nodeId][$locale]->key;
                    foreach ($references->entries as $entry) {
                        $idxEdges[] = $this->parityChecker->normalizeEdge(
                            nodeId: $key->document->nodeId,
                            locale: $key->document->locale,
                            revision: $key->revision,
                            kind: $entry->kind,
                            target: $entry->target,
                            fieldId: $entry->fieldId,
                            location: $entry->location,
                        );
                    }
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

        $beforeAliases = $beforeRevs === [] ? [] : DocumentNames::referenceAliases($this->documentRows, $scope, $beforeRevs);
        $beforeSections = EffectiveValuesResolver::resolveSectionsFromRevisions($beforeRevs, $beforeAliases);
        $afterSections = EffectiveValuesResolver::resolveSectionsFromRevisions($afterRevs, $afterAliases);

        $comparison = $this->pageComparator->comparePages(
            nodeIds: $nodeIds,
            beforeRevs: $beforeRevs,
            afterRevs: $afterRevs,
            beforeSections: $beforeSections,
            afterSections: $afterSections,
            lockedValuesByInstance: $beforeAfter->lockedValuesByInstance,
            themeDefaultsByBlock: $beforeAfter->themeDefaultsByBlock,
            beforeLockedValuesByInstance: $beforeAfter->beforeLockedValuesByInstance,
            beforeThemeDefaultsByBlock: $beforeAfter->beforeThemeDefaultsByBlock,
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
     * @param  array<string, string>  $aliases  Lowercased UUID => manifest key in $revs.
     */
    public function validateGraphIntegrity(array $revs, array $aliases = []): void
    {
        $this->graphValidator->validate($revs, $aliases);
    }
}
