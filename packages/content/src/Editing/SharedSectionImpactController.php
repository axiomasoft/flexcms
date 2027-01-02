<?php

declare(strict_types=1);

namespace Flex\Content\Editing;

use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Documents\SectionBody;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Filament\EditPage;
use Flex\Content\Internal\ContentAuthorizer;
use Flex\Content\Internal\DocumentRows;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Render\Data\BlockRegistry;

/**
 * Coordinates shared-section field edits, recursive impact previews, and explicit scope confirmations.
 */
final readonly class SharedSectionImpactController
{
    public function __construct(
        private BlockRegistry $registry,
    ) {}

    public function setSectionField(EditPage $page, string $fieldId, mixed $value): void
    {
        if (! $page->form instanceof FormState) {
            throw new ContentException('not_mounted', 422, 'EditPage must be mounted first.');
        }
        if ($page->form->kind !== NodeKind::Section) {
            throw new ContentException('section_required', 422, 'Section field edits require a loaded section document.');
        }
        if (! array_key_exists($fieldId, $page->form->sectionValues)) {
            throw new ContentException(
                'unknown_field',
                422,
                "Unknown section field '{$fieldId}'.",
                [['field' => $fieldId, 'code' => 'unknown_field']],
            );
        }

        $values = $page->form->sectionValues;
        $values[$fieldId] = FieldValueNormalizer::normalizeSectionValue($values[$fieldId], $value);
        $page->form = $page->form->withSectionValues($values);
        $page->activeSectionField = $fieldId;
        $page->focusInstance = null;
        $page->focusFieldId = $fieldId;
        $page->focusControl = "section:{$page->nodeId}:{$fieldId}";
        $page->status = 'changed';
        $page->hasUnsavedChanges = true;
    }

    /**
     * Resolves target section and field IDs before entering the site execution scope.
     *
     * @return array{0: string, 1: string}
     */
    public function resolveTarget(EditPage $page, ?string $sectionId, ?string $field): array
    {
        if ($sectionId === null && $page->form instanceof FormState && $page->form->kind !== NodeKind::Section) {
            throw new ContentException('section_required', 422, 'Compute section impact requires a loaded section document.');
        }
        $targetSectionId = $sectionId ?? $page->nodeId;
        if ($targetSectionId === '') {
            throw new ContentException('section_required', 422, 'Section ID is required to compute impact.');
        }
        $firstKey = $page->form instanceof FormState ? array_key_first($page->form->sectionValues) : null;
        $targetField = $field ?? $page->activeSectionField ?? (is_string($firstKey) ? $firstKey : null);
        if (! is_string($targetField) || $targetField === '') {
            throw new ContentException('unknown_field', 422, 'Section field is required to compute impact.');
        }

        return [$targetSectionId, $targetField];
    }

    /**
     * @param  ?array<string, mixed>  $beforeSectionValues
     * @param  ?array<string, mixed>  $afterSectionValues
     * @param  ?list<DraftDocument>  $pagesOverride
     * @return array{result: array<string, mixed>, before: array<string, mixed>, after: array<string, mixed>, pagesOverride: ?list<DraftDocument>}
     */
    public function computeSectionImpact(
        EditPage $page,
        ExecutionContext $scope,
        Principal $viewer,
        ContentAuthorizer $authorizer,
        DocumentRows $rows,
        ImpactPreview $impactPreview,
        string $targetSectionId,
        string $targetField,
        ?array $beforeSectionValues = null,
        ?array $afterSectionValues = null,
        ?array $pagesOverride = null,
    ): array {
        $authorizer->assertAllowed($scope, $viewer, 'preview', $targetSectionId);

        $resolvedBefore = $beforeSectionValues;
        if ($resolvedBefore === null) {
            if ($page->baselineSectionValues !== []) {
                $resolvedBefore = $page->baselineSectionValues;
            } else {
                $serverSection = $rows->readDraft($scope, new DocumentKey($scope, $targetSectionId, $page->locale));
                $resolvedBefore = ($serverSection instanceof DraftDocument && $serverSection->body instanceof SectionBody)
                    ? $serverSection->body->values
                    : [];
            }
        }
        $resolvedAfter = $afterSectionValues ?? ($page->form instanceof FormState && $page->form->kind === NodeKind::Section
            ? $page->form->sectionValues
            : $resolvedBefore);

        $result = $this->calculateSectionImpact(
            $page,
            $scope,
            $rows,
            $impactPreview,
            $targetSectionId,
            $targetField,
            $resolvedBefore,
            $resolvedAfter,
            $pagesOverride,
        );
        $page->activeSectionField = $targetField;
        $page->impactSummary = $result;
        $page->scopeConfirmed = false;
        $page->confirmedScopePayload = null;

        return [
            'result' => $result,
            'before' => $resolvedBefore,
            'after' => $resolvedAfter,
            'pagesOverride' => $pagesOverride,
        ];
    }

    /**
     * @param  ?array<string, mixed>  $beforeValues
     * @param  ?array<string, mixed>  $afterValues
     * @param  ?list<DraftDocument>  $pagesOverride
     * @return array{before: array<string, mixed>, after: array<string, mixed>, pagesOverride: ?list<DraftDocument>}
     */
    public function confirmScope(
        EditPage $page,
        ExecutionContext $scope,
        Principal $viewer,
        ContentAuthorizer $authorizer,
        DocumentRows $rows,
        ImpactPreview $impactPreview,
        ?array $beforeValues,
        ?array $afterValues,
        ?array $pagesOverride,
    ): array {
        $summary = $page->impactSummary;
        $rawSection = $summary['section'] ?? $page->nodeId;
        $sectionId = is_string($rawSection) ? $rawSection : $page->nodeId;
        $principal = $authorizer->assertAllowed($scope, $viewer, 'section_write', $sectionId);

        if ($summary === null) {
            throw new ContentException('impact_preview_required', 422, 'Compute section impact before confirming scope.', meta: ['site' => $scope->scope->scopeId]);
        }

        $rawField = $summary['field'] ?? $page->activeSectionField ?? '';
        $field = is_string($rawField) ? $rawField : '';
        if ($field === '') {
            throw new ContentException('unknown_field', 422, 'Section field is required to confirm scope.', meta: ['site' => $scope->scope->scopeId]);
        }

        if ($pagesOverride === null) {
            $serverSection = $rows->readDraft($scope, new DocumentKey($scope, $sectionId, $page->locale));
            $freshBefore = ($serverSection instanceof DraftDocument && $serverSection->body instanceof SectionBody)
                ? $serverSection->body->values
                : ($beforeValues ?? $page->baselineSectionValues);
            $freshAfter = ($page->form instanceof FormState && $page->form->kind === NodeKind::Section)
                ? $page->form->sectionValues
                : ($afterValues ?? $freshBefore);
        } else {
            $freshBefore = $beforeValues ?? $page->baselineSectionValues;
            $freshAfter = $afterValues ?? $freshBefore;
        }

        $freshImpact = $this->calculateSectionImpact(
            $page,
            $scope,
            $rows,
            $impactPreview,
            $sectionId,
            $field,
            $freshBefore,
            $freshAfter,
            $pagesOverride,
        );

        if ($this->comparableImpact($summary) !== $this->comparableImpact($freshImpact)) {
            $page->scopeConfirmed = false;
            $page->confirmedScopePayload = null;
            $page->impactSummary = $freshImpact;
            if ($pagesOverride === null) {
                $page->baselineSectionValues = $freshBefore;
            }
            throw new ContentException(
                'impact_changed',
                409,
                'Масштаб изменения секции изменился. Проверьте обновлённый расчёт и подтвердите снова.',
                [['field' => $field, 'code' => 'impact_changed']],
                ['site' => $scope->scope->scopeId],
            );
        }

        $page->scopeConfirmed = true;
        $page->confirmedScopePayload = [
            'siteId' => $scope->scope->scopeId,
            'section' => $sectionId,
            'field' => $field,
            'connectedPages' => $freshImpact['connectedPages'],
            'changedPages' => $freshImpact['changedPages'],
            'exceptions' => $freshImpact['exceptions'],
            'affectedPlacements' => $freshImpact['affectedPlacements'],
            'effectiveByPage' => $freshImpact['effectiveByPage'],
            'effectiveByPlacement' => $freshImpact['effectiveByPlacement'],
            'confirmedBy' => $principal->principalId(),
            'summary' => (string) $freshImpact['summary'],
        ];
        $page->announcements[] = 'Масштаб подтверждён: '.$page->confirmedScopePayload['summary'];

        return ['before' => $freshBefore, 'after' => $freshAfter, 'pagesOverride' => $pagesOverride];
    }

    /**
     * Resolve downstream section inheritance before comparing every placement, including local exceptions.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, mixed>
     */
    public function sharedImpact(
        EditPage $page,
        ExecutionContext $scope,
        Principal $viewer,
        ContentAuthorizer $authorizer,
        DocumentRows $rows,
        ImpactPreview $impactPreview,
        string $sectionId,
        string $field,
        array $before,
        array $after,
    ): array {
        $authorizer->assertAllowed($scope, $viewer, 'read');
        $raw = $versions = [];
        foreach ($rows->sectionIds($scope) as $id) {
            $authorizer->assertAllowed($scope, $viewer, 'read', $id);
            $key = new DocumentKey($scope, $id, $page->locale);
            $revision = $rows->latestRevisionNumber($scope, $key);
            $active = $rows->readDraft($scope, $key);
            $versions[$id] = ['revision' => $revision, 'draft' => $active?->version];
            $document = $revision > 0 ? $rows->read($scope, new RevisionKey($key, $revision)) : $active;
            if ($document?->body instanceof SectionBody) {
                $raw[$id] = $document->body->values;
            }
        }
        $raw[$sectionId] = $before;

        $dependencies = [];
        $resolve = function (string $id, bool $changed, array $chain = []) use (&$resolve, &$dependencies, $versions, $raw, $sectionId, $after): array {
            if (in_array($id, $chain, true) || ! isset($raw[$id])) {
                throw new ContentException('section_cycle', 409, 'Section dependency changed.');
            }
            $dependencies[$id] = $versions[$id];
            $values = $changed && $id === $sectionId ? $after : $raw[$id];
            $parent = $values['preset'] ?? null;

            return is_string($parent) ? array_replace($resolve($parent, $changed, [...$chain, $id]), $values) : $values;
        };
        $depends = function (string $id, array $chain = []) use (&$depends, $raw, $sectionId): bool {
            if ($id === $sectionId) {
                return true;
            }
            if (in_array($id, $chain, true)) {
                throw new ContentException('section_cycle', 409, 'Section dependency changed.');
            }
            $parent = $raw[$id]['preset'] ?? null;

            return is_string($parent) && $depends($parent, [...$chain, $id]);
        };

        $pages = array_column($rows->readPageDrafts($scope, $page->locale), $page->locale);
        $registry = $this->registry;
        $result = null;
        foreach (array_keys($raw) as $id) {
            if (! $depends($id)) {
                continue;
            }
            /** @var array<string, mixed> $beforeResolved */
            $beforeResolved = $resolve($id, false);
            /** @var array<string, mixed> $afterResolved */
            $afterResolved = $resolve($id, true);
            $impact = $impactPreview->compareSharedSection(
                $id,
                $field,
                $pages,
                $beforeResolved,
                $afterResolved,
                lockedValuesByInstance: $page->lockedValuesByInstance,
                registry: $registry,
                themeDefaultsByBlock: $page->themeDefaultsByBlock,
            );
            if ($result === null) {
                $result = $impact;

                continue;
            }
            foreach (['affectedPlacements', 'exceptions', 'detachedCopies'] as $key) {
                $result[$key] = [...$result[$key], ...$impact[$key]];
            }
            $result['effectiveByPlacement'] += $impact['effectiveByPlacement'];
        }
        if ($result === null) {
            throw new ContentException('section_not_found', 404, 'Section dependency graph is empty.');
        }
        ksort($dependencies, SORT_STRING);
        $result['dependencyDigest'] = hash('sha256', json_encode($dependencies, JSON_THROW_ON_ERROR));
        $result['effectiveByPage'] = ImpactPreview::effectiveByPage($result['affectedPlacements']);

        $connected = $changed = [];
        foreach ($result['affectedPlacements'] as $placement) {
            $connected[$placement['nodeId']] = true;
            if ($placement['changed']) {
                $changed[$placement['nodeId']] = true;
            }
        }
        $result['connectedPages'] = array_keys($connected);
        $result['changedPages'] = array_keys($changed);
        sort($result['connectedPages'], SORT_STRING);
        sort($result['changedPages'], SORT_STRING);
        $result['section'] = $sectionId;
        $result['summary'] = 'Связано страниц — '.count($result['connectedPages']).', изменится — '.count($result['changedPages']).'.';

        return $result;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    public function comparableImpact(array $summary): array
    {
        return [
            'section' => (string) ($summary['section'] ?? ''),
            'field' => (string) ($summary['field'] ?? ''),
            'dependencyDigest' => $summary['dependencyDigest'] ?? null,
            'connectedPages' => array_values($summary['connectedPages'] ?? []),
            'changedPages' => array_values($summary['changedPages'] ?? []),
            'exceptions' => array_values($summary['exceptions'] ?? []),
            'detachedCopies' => array_values($summary['detachedCopies'] ?? []),
            'effectiveByPage' => $summary['effectiveByPage'] ?? [],
            'effectiveByPlacement' => $summary['effectiveByPlacement'] ?? [],
            'affectedPlacements' => array_values($summary['affectedPlacements'] ?? []),
        ];
    }

    /**
     * @param  array<string, mixed>  $beforeValues
     * @param  array<string, mixed>  $afterValues
     * @param  ?list<DraftDocument>  $pagesOverride
     * @return array<string, mixed>
     */
    private function calculateSectionImpact(
        EditPage $page,
        ExecutionContext $scope,
        DocumentRows $rows,
        ImpactPreview $impactPreview,
        string $sectionId,
        string $field,
        array $beforeValues,
        array $afterValues,
        ?array $pagesOverride = null,
    ): array {
        $pages = $pagesOverride ?? array_column($rows->readPageDrafts($scope, $page->locale), $page->locale);

        return $impactPreview->compareSharedSection(
            sectionId: $sectionId,
            field: $field,
            pages: $pages,
            beforeSectionValues: $beforeValues,
            afterSectionValues: $afterValues,
            lockedValuesByInstance: $page->lockedValuesByInstance,
            registry: $this->registry,
            themeDefaultsByBlock: $page->themeDefaultsByBlock,
        );
    }
}
