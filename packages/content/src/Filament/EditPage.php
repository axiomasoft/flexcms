<?php

declare(strict_types=1);

namespace FlexCMS\Content\Filament;

use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\Editing\DraftReceipt;
use FlexCMS\Content\Editing\FormState;
use FlexCMS\Content\Editing\ImpactPreview;
use FlexCMS\Content\Editing\PageDraftMapper;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Internal\ContentAuthorizer;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Content\Preview\DraftVersion;
use FlexCMS\Content\Preview\FieldTarget;
use FlexCMS\Content\Preview\IssuePreview;
use FlexCMS\Content\Preview\PreviewSelection;
use FlexCMS\Content\Preview\PreviewTicket;
use FlexCMS\Content\Preview\ResolveSelection;
use FlexCMS\Content\SaveDraft;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Studio\Pickup\Queries\RecordSnapshot;

/**
 * Thin Filament / Livewire editor panel adapter owned by CMS Content.
 *
 * Boundaries (S):
 * - Extends Livewire\Component (like App\Bridge\Admin\EditNode) and re-resolves SiteScope + Viewer on EVERY action.
 * - Holds only safe Wireable DTOs (FormState, DraftReceipt, PreviewTicket, FieldTarget), never Eloquent models.
 * - Never instantiates Publication from its constructor.
 * - Serializes saves with explicit state machine: loaded -> changed -> submitting -> accepted|unknown|stale|field_error|denied.
 * - Tracks keyboard focus anchor (instance + fieldId / add-block) across reorder, delete, and narrow-screen preview toggles.
 * - Connects ImpactPreview for explicit shared-section scope confirmation (4/6 -> 4/8 -> 8/8 handoff to T11).
 */
final class EditPage extends Component
{
    #[Locked]
    public string $nodeId = '';

    #[Locked]
    public string $locale = 'ru';

    #[Locked]
    public ?int $resumeRevision = null;

    public string $sessionId = 'panel-session';
    public string $theme = 'agency';
    public ?string $siteAlias = null;

    public string $status = 'idle'; // idle|loaded|changed|submitting|accepted|unknown|stale|field_error|denied
    public ?FormState $form = null;
    public ?DraftReceipt $lastReceipt = null;
    public ?PreviewTicket $activePreview = null;
    public ?FieldTarget $selectedTarget = null;
    public ?array $conflictDetails = null;
    public ?array $fieldErrors = null;

    // Shared-section scope confirmation state (T09-R1-13 -> T11 handoff)
    /** @var array<string, mixed> */
    public array $baselineSectionValues = [];
    public ?string $activeSectionField = null;
    public ?array $impactSummary = null;
    public bool $scopeConfirmed = false;
    public ?array $confirmedScopePayload = null;

    // Keyboard & narrow-screen focus protocol
    public ?string $focusInstance = null;
    public ?string $focusFieldId = null;
    public string $focusControl = 'add-block';
    public string $activePane = 'form'; // form|preview
    public bool $hasUnsavedChanges = false;
    /** @var list<string> */
    public array $announcements = [];

    // Context overrides (safe scalar/array maps serialized across Livewire round-trips)
    /** @var array<string, array<string, mixed>> */
    public array $sharedSections = [];
    /** @var array<string, array<string, mixed>> */
    public array $lockedValuesByInstance = [];
    /** @var array<string, array<string, mixed>> */
    public array $themeDefaultsByBlock = [];

    // Serialized in-flight save state
    private ?DraftPatch $inFlightPatch = null;
    /** @var list<array<string, mixed>> */
    private array $pendingLocalEdits = [];
    private ?RecordSnapshot $pickupSnapshot = null;
    /** @var ?array<string, mixed> */
    private ?array $impactBeforeValues = null;
    /** @var ?array<string, mixed> */
    private ?array $impactAfterValues = null;
    /** @var ?list<DraftDocument> */
    private ?array $impactPagesOverride = null;

    public function __construct(
        private ?DocumentRows $rows = null,
        private ?PageDraftMapper $mapper = null,
        private ?SaveDraft $saveDraft = null,
        private ?IssuePreview $issuePreview = null,
        private ?ResolveSelection $resolveSelection = null,
        private ?ContentAuthorizer $authorizer = null,
        private ?ImpactPreview $impactPreview = null,
    ) {}

    /**
     * @param array<string, array<string, mixed>> $sharedSections
     * @param array<string, array<string, mixed>> $lockedValuesByInstance
     * @param array<string, array<string, mixed>> $themeDefaultsByBlock
     */
    public function configureContext(
        string $sessionId,
        string $theme = 'agency',
        ?string $siteAlias = null,
        array $sharedSections = [],
        array $lockedValuesByInstance = [],
        array $themeDefaultsByBlock = [],
        ?RecordSnapshot $pickupSnapshot = null,
    ): void {
        $this->sessionId = $sessionId;
        $this->theme = $theme;
        $this->siteAlias = $siteAlias;
        $this->sharedSections = $sharedSections;
        $this->lockedValuesByInstance = $lockedValuesByInstance;
        $this->themeDefaultsByBlock = $themeDefaultsByBlock;
        $this->pickupSnapshot = $pickupSnapshot;
    }

    public function mount(
        string $nodeId,
        string $locale = 'ru',
        string $theme = '',
        ?string $siteAlias = null,
        string $sessionId = '',
    ): void {
        $this->nodeId = $nodeId;
        $this->locale = $locale;
        if ($theme !== '') {
            $this->theme = $theme;
        }
        if ($siteAlias !== null) {
            $this->siteAlias = $siteAlias;
        }
        if ($sessionId !== '') {
            $this->sessionId = $sessionId;
        }

        $this->withSite(function (SiteScope $scope, Viewer $viewer): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'preview', $this->nodeId);
            if ($this->rows()->readDraft($scope, new DocumentKey($scope, $this->nodeId, $this->locale)) === null
                && ($this->rows()->findNode($scope, $this->nodeId)['kind'] ?? null) === NodeKind::Menu) {
                $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId);
                $this->form = null;
                return;
            }
            $draft = $this->loadServerDraft($scope);
            $this->form = $this->mapper()->toForm(
                scope: $scope,
                viewer: $viewer,
                document: $draft,
                sharedSectionsOverride: $this->sharedSections,
                lockedOverride: $this->lockedValuesByInstance,
                pickupSnapshot: $this->resolveSnapshot($scope),
            );
            $this->status = 'loaded';
            $this->hasUnsavedChanges = false;
            $this->conflictDetails = null;
            $this->fieldErrors = null;
            $this->impactSummary = null;
            $this->impactBeforeValues = null;
            $this->impactAfterValues = null;
            $this->impactPagesOverride = null;
            $this->scopeConfirmed = false;
            $this->confirmedScopePayload = null;
            if ($this->form->kind === NodeKind::Section) {
                $this->baselineSectionValues = $this->form->sectionValues;
                $firstKey = array_key_first($this->form->sectionValues);
                $this->activeSectionField = is_string($firstKey) ? $firstKey : null;
            } else {
                $this->baselineSectionValues = [];
                $this->activeSectionField = null;
            }
            $this->setInitialFocus();
        });
    }

    public function hydrate(): void
    {
        $this->withSite(function (SiteScope $scope, Viewer $viewer): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'preview', $this->nodeId);
        });
    }

    /**
     * Applies a local edit in the panel form (marks form changed; if a save is in-flight,
     * queues the edit so a returning save response never wipes newer edits!).
     */
    public function setLocalField(string $instance, string $fieldId, mixed $value, string $mode = 'local'): void
    {
        if ($this->form === null) {
            throw new ContentException('not_mounted', 422, 'EditPage must be mounted first.');
        }

        // Coerce integer strings coming from HTML <input type="number"> only when schema declares integer
        $normalizedValue = $this->normalizeUiFieldValue($instance, $fieldId, $value, $mode);

        if ($this->status === 'submitting' || $this->status === 'unknown') {
            $this->pendingLocalEdits[] = [
                'kind' => 'set_field',
                'instance' => $instance,
                'fieldId' => $fieldId,
                'value' => $normalizedValue,
                'mode' => $mode,
            ];
            $this->hasUnsavedChanges = true;
            return;
        }

        $this->applyLocalFieldToForm($instance, $fieldId, $normalizedValue, $mode);
        $this->focusInstance = $instance;
        $this->focusFieldId = $fieldId;
        $this->focusControl = "field:{$instance}:{$fieldId}";
        $this->status = 'changed';
        $this->hasUnsavedChanges = true;
    }

    public function setVariant(string $slotName, string $instance, ?string $variant): void
    {
        if ($this->form === null || !isset($this->form->slots[$slotName])) {
            throw new ContentException('unknown_slot', 422, "Slot '{$slotName}' not loaded.");
        }

        $slots = $this->form->slots;
        $found = false;
        foreach ($slots[$slotName] as &$item) {
            if (($item['instance'] ?? null) === $instance) {
                $item['variant'] = $variant === '' ? null : $variant;
                $found = true;
                break;
            }
        }
        unset($item);

        if (!$found) {
            throw new ContentException('unknown_instance', 422, "Placement '{$instance}' not found in '{$slotName}'.");
        }

        $this->form = $this->form->withSlots($slots);
        $this->focusInstance = $instance;
        $this->focusFieldId = 'variant';
        $this->focusControl = "variant:{$instance}";
        $this->status = 'changed';
        $this->hasUnsavedChanges = true;
    }

    public function resetField(string $instance, string $fieldId): void
    {
        $this->setLocalField($instance, $fieldId, null, 'reset');
    }

    /**
     * Updates a field in a loaded shared section (`NodeKind::Section`) and invalidates any stale impact confirmation.
     */
    public function setSectionField(string $fieldId, mixed $value): void
    {
        if ($this->form === null) {
            throw new ContentException('not_mounted', 422, 'EditPage must be mounted first.');
        }
        if ($this->form->kind !== NodeKind::Section) {
            throw new ContentException('section_required', 422, 'Section field edits require a loaded section document.');
        }
        if (!array_key_exists($fieldId, $this->form->sectionValues)) {
            throw new ContentException(
                'unknown_field',
                422,
                "Unknown section field '{$fieldId}'.",
                [['field' => $fieldId, 'code' => 'unknown_field']],
            );
        }

        $existing = $this->form->sectionValues[$fieldId];
        $normalized = $value;
        if (is_string($value)) {
            if (is_int($existing) && preg_match('/^-?[0-9]+$/', $value) === 1) {
                $normalized = (int) $value;
            } elseif (is_bool($existing) && ($value === 'true' || $value === 'false')) {
                $normalized = $value === 'true';
            }
        }

        $values = $this->form->sectionValues;
        $values[$fieldId] = $normalized;
        $this->form = $this->form->withSectionValues($values);
        $this->activeSectionField = $fieldId;
        $this->focusInstance = null;
        $this->focusFieldId = $fieldId;
        $this->focusControl = "section:{$this->nodeId}:{$fieldId}";
        $this->status = 'changed';
        $this->hasUnsavedChanges = true;
        $this->impactSummary = null;
        $this->impactBeforeValues = null;
        $this->impactAfterValues = null;
        $this->impactPagesOverride = null;
        $this->scopeConfirmed = false;
        $this->confirmedScopePayload = null;
    }

    public function copyBlock(string $slotName, string $instance): void
    {
        if ($this->form === null || !isset($this->form->slots[$slotName])) {
            throw new ContentException('unknown_slot', 422, "Slot '{$slotName}' not loaded.");
        }

        $items = $this->form->slots[$slotName];
        $idx = null;
        foreach ($items as $i => $item) {
            if (($item['instance'] ?? null) === $instance) {
                $idx = $i;
                break;
            }
        }
        if ($idx === null) {
            throw new ContentException('unknown_instance', 422, "Placement '{$instance}' not found in '{$slotName}'.");
        }

        array_splice($items, $idx + 1, 0, [[
            'action' => 'copy',
            'sourceInstance' => $instance,
            'instance' => $instance.'-pending-copy',
            'type' => (string) ($items[$idx]['type'] ?? ''),
            'fields' => [],
            'slots' => [],
        ]]);

        $slots = $this->form->slots;
        $slots[$slotName] = array_values($items);
        $this->form = $this->form->withSlots($slots);
        $this->focusInstance = $instance;
        $this->focusFieldId = null;
        $this->focusControl = "block:{$instance}";
        $this->announcements[] = sprintf('Создана копия блока %s', $instance);
        $this->status = 'changed';
        $this->hasUnsavedChanges = true;
    }

    /**
     * Keyboard-accessible move up/down keeping focus on the moved block and announcing new position.
     */
    public function moveBlock(string $slotName, string $instance, int $delta): void
    {
        if ($this->form === null || !isset($this->form->slots[$slotName])) {
            throw new ContentException('unknown_slot', 422, "Slot '{$slotName}' not loaded.");
        }

        $items = $this->form->slots[$slotName];
        $idx = null;
        foreach ($items as $i => $item) {
            if (($item['instance'] ?? null) === $instance) {
                $idx = $i;
                break;
            }
        }
        if ($idx === null) {
            throw new ContentException('unknown_instance', 422, "Placement '{$instance}' not found in '{$slotName}'.");
        }

        $targetIdx = $idx + $delta;
        if ($targetIdx < 0 || $targetIdx >= count($items)) {
            return;
        }

        $moved = $items[$idx];
        array_splice($items, $idx, 1);
        array_splice($items, $targetIdx, 0, [$moved]);

        $slots = $this->form->slots;
        $slots[$slotName] = array_values($items);
        $this->form = $this->form->withSlots($slots);
        $this->focusInstance = $instance;
        $this->focusFieldId = null;
        $this->focusControl = "block:{$instance}";
        $this->announcements[] = sprintf('Блок %s перемещён на позицию %d из %d', $instance, $targetIdx + 1, count($items));
        $this->status = 'changed';
        $this->hasUnsavedChanges = true;
    }

    /**
     * Keyboard-accessible delete moving focus to the neighboring block or 'add-block' when list becomes empty.
     */
    public function removeBlock(string $slotName, string $instance): void
    {
        if ($this->form === null || !isset($this->form->slots[$slotName])) {
            throw new ContentException('unknown_slot', 422, "Slot '{$slotName}' not loaded.");
        }

        $items = $this->form->slots[$slotName];
        $idx = null;
        foreach ($items as $i => $item) {
            if (($item['instance'] ?? null) === $instance) {
                $idx = $i;
                break;
            }
        }
        if ($idx === null) {
            throw new ContentException('unknown_instance', 422, "Placement '{$instance}' not found.");
        }

        $items[$idx]['action'] = 'delete';
        $slots = $this->form->slots;
        $slots[$slotName] = $items;
        $this->form = $this->form->withSlots($slots);

        $remaining = array_values(array_filter(
            $items,
            static fn (array $it): bool => ($it['action'] ?? 'keep') !== 'delete',
        ));
        if ($remaining === []) {
            $this->focusInstance = null;
            $this->focusFieldId = null;
            $this->focusControl = 'add-block';
        } else {
            $neighbor = $remaining[min($idx, count($remaining) - 1)];
            $this->focusInstance = (string) $neighbor['instance'];
            $this->focusFieldId = null;
            $this->focusControl = 'block:'.$this->focusInstance;
        }

        $this->status = 'changed';
        $this->hasUnsavedChanges = true;
    }

    /**
     * Narrow-screen toggle between form and preview while preserving focus anchor (instance + fieldId).
     */
    public function switchPane(string $pane): void
    {
        if (!in_array($pane, ['form', 'preview'], true)) {
            throw new ContentException('invalid_pane', 422, "Unsupported pane '{$pane}'.");
        }
        $this->activePane = $pane;
        if ($pane === 'form' && $this->focusInstance !== null) {
            $this->focusControl = $this->focusFieldId !== null
                ? "field:{$this->focusInstance}:{$this->focusFieldId}"
                : "block:{$this->focusInstance}";
        }
    }

    /**
     * Computes recursive ImpactPreview for a shared-section edit and displays affected pages/placements/exceptions
     * for explicit editor scope confirmation prior to T11 handoff.
     *
     * @param ?array<string, mixed> $beforeSectionValues
     * @param ?array<string, mixed> $afterSectionValues
     * @param ?list<DraftDocument> $pagesOverride
     * @return array<string, mixed>
     */
    public function computeSectionImpact(
        ?string $sectionId = null,
        ?string $field = null,
        ?array $beforeSectionValues = null,
        ?array $afterSectionValues = null,
        ?array $pagesOverride = null,
    ): array {
        if ($sectionId === null && $this->form !== null && $this->form->kind !== NodeKind::Section) {
            throw new ContentException('section_required', 422, 'Compute section impact requires a loaded section document.');
        }

        $targetSectionId = $sectionId ?? $this->nodeId;
        if ($targetSectionId === '') {
            throw new ContentException('section_required', 422, 'Section ID is required to compute impact.');
        }

        $firstSectionKey = $this->form !== null ? array_key_first($this->form->sectionValues) : null;
        $targetField = $field ?? $this->activeSectionField ?? (is_string($firstSectionKey) ? $firstSectionKey : null);
        if (!is_string($targetField) || $targetField === '') {
            throw new ContentException('unknown_field', 422, 'Section field is required to compute impact.');
        }

        $result = [];
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use ($targetSectionId, $targetField, $beforeSectionValues, $afterSectionValues, $pagesOverride, &$result): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'preview', $targetSectionId);

            $resolvedBefore = $beforeSectionValues;
            if ($resolvedBefore === null) {
                if ($this->baselineSectionValues !== []) {
                    $resolvedBefore = $this->baselineSectionValues;
                } else {
                    $serverSection = $this->rows()->readDraft($scope, new DocumentKey($scope, $targetSectionId, $this->locale));
                    $resolvedBefore = ($serverSection !== null && $serverSection->body instanceof SectionBody)
                        ? $serverSection->body->values
                        : [];
                }
            }
            $resolvedAfter = $afterSectionValues ?? ($this->form !== null && $this->form->kind === NodeKind::Section
                ? $this->form->sectionValues
                : $resolvedBefore);

            $result = $this->calculateSectionImpact(
                scope: $scope,
                sectionId: $targetSectionId,
                field: $targetField,
                beforeValues: $resolvedBefore,
                afterValues: $resolvedAfter,
                pagesOverride: $pagesOverride,
            );
            $this->activeSectionField = $targetField;
            $this->impactSummary = $result;
            $this->impactBeforeValues = $resolvedBefore;
            $this->impactAfterValues = $resolvedAfter;
            $this->impactPagesOverride = $pagesOverride;
            $this->scopeConfirmed = false;
            $this->confirmedScopePayload = null;
        });

        return $result;
    }

    /**
     * Explicit editor confirmation of computed shared-section impact scope (passed forward to T11).
     * Re-checks `section_write` permission and re-reads current DB dependencies before confirming;
     * rejects stale impact with 409 `impact_changed` and refreshes `$this->impactSummary`.
     */
    public function confirmScope(): void
    {
        $this->withSite(function (SiteScope $scope, Viewer $viewer): void {
            $sectionId = (string) ($this->impactSummary['section'] ?? $this->nodeId);
            $principal = $this->authorizer()->assertAllowed($scope, $viewer, 'section_write', $sectionId);

            if ($this->impactSummary === null) {
                throw new ContentException(
                    'impact_preview_required',
                    422,
                    'Compute section impact before confirming scope.',
                    meta: ['site' => $scope->siteId],
                );
            }

            $field = (string) ($this->impactSummary['field'] ?? $this->activeSectionField ?? '');
            if ($field === '') {
                throw new ContentException(
                    'unknown_field',
                    422,
                    'Section field is required to confirm scope.',
                    meta: ['site' => $scope->siteId],
                );
            }

            if ($this->impactPagesOverride === null) {
                $serverSection = $this->rows()->readDraft($scope, new DocumentKey($scope, $sectionId, $this->locale));
                $freshBefore = ($serverSection !== null && $serverSection->body instanceof SectionBody)
                    ? $serverSection->body->values
                    : ($this->impactBeforeValues ?? $this->baselineSectionValues);
                $freshAfter = ($this->form !== null && $this->form->kind === NodeKind::Section)
                    ? $this->form->sectionValues
                    : ($this->impactAfterValues ?? $freshBefore);
            } else {
                $freshBefore = $this->impactBeforeValues ?? $this->baselineSectionValues;
                $freshAfter = $this->impactAfterValues ?? $freshBefore;
            }

            $freshImpact = $this->calculateSectionImpact(
                scope: $scope,
                sectionId: $sectionId,
                field: $field,
                beforeValues: $freshBefore,
                afterValues: $freshAfter,
                pagesOverride: $this->impactPagesOverride,
            );

            if ($this->comparableImpact($this->impactSummary) !== $this->comparableImpact($freshImpact)) {
                $this->scopeConfirmed = false;
                $this->confirmedScopePayload = null;
                $this->impactSummary = $freshImpact;
                $this->impactBeforeValues = $freshBefore;
                $this->impactAfterValues = $freshAfter;
                if ($this->impactPagesOverride === null) {
                    $this->baselineSectionValues = $freshBefore;
                }

                throw new ContentException(
                    'impact_changed',
                    409,
                    'Масштаб изменения секции изменился. Проверьте обновлённый расчёт и подтвердите снова.',
                    [['field' => $field, 'code' => 'impact_changed']],
                    ['site' => $scope->siteId],
                );
            }

            $this->scopeConfirmed = true;
            $this->confirmedScopePayload = [
                'siteId' => $scope->siteId,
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
            $this->announcements[] = 'Масштаб подтверждён: '.$this->confirmedScopePayload['summary'];
        });
    }

    /**
     * Discards unsaved local changes by reloading the server draft.
     */
    public function discardUnsaved(): void
    {
        $this->pendingLocalEdits = [];
        $this->inFlightPatch = null;
        $this->mount($this->nodeId, $this->locale);
    }

    public function setPageMetadata(string $field, mixed $value): void
    {
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use ($field, $value): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId);
            if ($this->form === null || $this->form->kind !== NodeKind::Page || !in_array($field, ['slug', 'title', 'description', 'index', 'parentId'], true)) {
                throw new ContentException('invalid_input', 422, 'Unknown page metadata.');
            }
            if ($this->status === 'submitting' || $this->status === 'unknown') {
                $this->pendingLocalEdits[] = ['kind' => 'set_page_metadata', 'fieldId' => $field, 'value' => $value];
                $this->hasUnsavedChanges = true;
                return;
            }
            $this->applyPageMetadataToForm($field, $value);
            $this->hasUnsavedChanges = true;
            $this->status = 'changed';
        });
    }

    private function applyPageMetadataToForm(string $field, mixed $value): void
    {
        $state = $this->form->toLivewire();
        if ($field === 'parentId') {
            if ($value !== null && !is_string($value)) {
                throw new ContentException('invalid_parent_id', 422, 'Parent must be a page ID.');
            }
            $state['parentId'] = $value === '' ? null : $value;
        } elseif ($field === 'slug') {
            if (!is_string($value)) {
                throw new ContentException('invalid_slug', 422, 'Slug must be a string.');
            }
            $state['slug'] = $value;
        } else {
            $state['seo'][$field] = $value;
        }
        $this->form = FormState::fromLivewire($state);
    }

    /** Uses Publication's existing root-page convention; saving remains explicit. */
    public function chooseHome(): void
    {
        $this->setPageMetadata('parentId', null);
        $this->setPageMetadata('slug', 'home');
    }

    public function openMenu(): void
    {
        $this->withSite(function (SiteScope $scope, Viewer $viewer): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'write', 'main-menu');
            $id = 'main-menu';
            try {
                $id = app(\FlexCMS\Content\CreateMenu::class)->handle($scope, $viewer, $this->locale);
            } catch (ContentException $e) {
                if ($e->errorCode !== 'revision_exists') {
                    throw $e;
                }
            }
            $this->redirect('/admin/content/editor/'.$id.'?locale='.rawurlencode($this->locale));
        });
    }

    /** Explicitly stage a saved menu for repair before the first write. */
    public function selectMenuRevision(int $revision): void
    {
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use ($revision): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId);
            $key = new DocumentKey($scope, $this->nodeId, $this->locale);
            if (($this->rows()->findNode($scope, $this->nodeId)['kind'] ?? null) !== NodeKind::Menu) {
                throw new ContentException('hidden', 404, 'Menu not found.');
            }
            if ($this->rows()->readDraft($scope, $key) !== null) {
                throw new ContentException('stale_draft', 409, 'An active draft already exists.');
            }
            $initial = $this->rows()->read($scope, new RevisionKey($key, $revision))->toDraftDocument();
            $this->resumeRevision = $revision;
            $this->form = $this->mapper()->toForm($scope, $viewer, $initial);
            $this->status = 'changed';
            $this->hasUnsavedChanges = true;
            $this->inFlightPatch = null;
        });
    }

    private function menuRevisions(): array
    {
        $revisions = [];
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use (&$revisions): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId);
            if (($this->rows()->findNode($scope, $this->nodeId)['kind'] ?? null) === NodeKind::Menu) {
                $latest = $this->rows()->latestRevisionNumber($scope, new DocumentKey($scope, $this->nodeId, $this->locale));
                $revisions = $latest > 0 ? range($latest, 1) : [];
            }
        });
        return $revisions;
    }

    public function setMenuItem(int $index, string $field, string $value): void
    {
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use ($index, $field, $value): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId);
            if ($this->form?->kind !== NodeKind::Menu || !in_array($field, ['label', 'nodeId', 'href'], true)
                || !isset($this->form->menuItems[$index])) {
                throw new ContentException('invalid_menu_item', 422, 'Unknown menu item or field.');
            }
            $items = $this->form->menuItems;
            if ($field === 'nodeId' || $field === 'href') {
                unset($items[$index]['nodeId'], $items[$index]['href']);
            }
            $items[$index][$field] = $value;
            $this->form = $this->form->withMenuItems($items);
            $this->hasUnsavedChanges = true;
            $this->status = 'changed';
        });
    }

    public function addMenuItem(): void
    {
        $this->withSite(function (SiteScope $scope, Viewer $viewer): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId);
            if ($this->form?->kind !== NodeKind::Menu) {
                throw new ContentException('invalid_menu_body', 422, 'A menu is required.');
            }
            $this->form = $this->form->withMenuItems([...$this->form->menuItems, ['label' => '', 'nodeId' => '']]);
            $this->hasUnsavedChanges = true;
            $this->status = 'changed';
        });
    }

    public function moveMenuItem(int $index, int $direction): void
    {
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use ($index, $direction): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId);
            if ($this->form?->kind !== NodeKind::Menu || !in_array($direction, [-1, 1], true)) {
                throw new ContentException('invalid_menu_order', 422, 'Invalid menu order.');
            }
            $items = $this->form->menuItems;
            $next = $index + $direction;
            if (isset($items[$index], $items[$next])) {
                [$items[$index], $items[$next]] = [$items[$next], $items[$index]];
                $this->form = $this->form->withMenuItems($items);
                $this->hasUnsavedChanges = true;
                $this->status = 'changed';
            }
        });
    }

    public function removeMenuItem(int $index): void
    {
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use ($index): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId);
            if ($this->form?->kind !== NodeKind::Menu || !isset($this->form->menuItems[$index])) {
                throw new ContentException('invalid_menu_item', 422, 'Unknown menu item.');
            }
            $items = $this->form->menuItems;
            array_splice($items, $index, 1);
            $this->form = $this->form->withMenuItems($items);
            $this->hasUnsavedChanges = true;
            $this->status = 'changed';
        });
    }

    private function navigationTargets(): array
    {
        $targets = [];
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use (&$targets): void {
            $targets = array_values(array_filter(app(\FlexCMS\Content\PageWorkspace::class)->index($scope, $viewer),
                fn (array $page): bool => $page['locale'] === $this->locale));
        });
        return $targets;
    }

    public function discardDraft(): void
    {
        $this->withSite(function (SiteScope $scope, Viewer $viewer): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId);
            if ($this->form === null || $this->form->expectedVersion < 1) {
                throw new ContentException('stale_draft', 409, 'No active draft.');
            }
            $this->saveDraft()->discardDraft($scope, $viewer, new DocumentKey($scope, $this->nodeId, $this->locale), $this->form->expectedVersion);
            $this->form = null;
            $this->resumeRevision = null;
            $this->activePreview = null;
            $this->inFlightPatch = null;
            $this->pendingLocalEdits = [];
            $this->hasUnsavedChanges = false;
            $this->redirect('/admin');
        });
    }

    /** Saves a sparse DraftPatch, retaining the exact in-flight command for network retries. */
    public function save(?string $operationKey = null, bool $simulateNetworkDropAfterWrite = false): void
    {
        if ($this->form === null) {
            throw new ContentException('not_mounted', 422, 'EditPage must be mounted before save.');
        }

        $prevFocusInstance = $this->focusInstance;
        $prevFocusFieldId = $this->focusFieldId;
        $prevFocusControl = $this->focusControl;

        $this->withSite(function (SiteScope $scope, Viewer $viewer) use ($operationKey, $simulateNetworkDropAfterWrite, $prevFocusInstance, $prevFocusFieldId, $prevFocusControl): void {
            try {
                // If retrying an unknown(k) timeout, re-send the EXACT same in-flight patch & key!
                if ($this->status === 'unknown' && $this->inFlightPatch !== null) {
                    $patch = $this->inFlightPatch;
                } else {
                    $base = $this->loadServerDraft($scope);
                    $patch = $this->mapper()->patch(
                        scope: $scope,
                        viewer: $viewer,
                        form: $this->form,
                        base: $base,
                        operationKey: $operationKey ?? (($this->resumeRevision === null ? 'panel-' : 'menu-resume-').bin2hex(random_bytes(8))),
                        sharedSectionsOverride: $this->sharedSections,
                        lockedOverride: $this->lockedValuesByInstance,
                    );
                    if ($patch->isEmpty() && $this->resumeRevision === null) {
                        $this->status = 'loaded';
                        $this->hasUnsavedChanges = false;
                        return;
                    }
                    $this->inFlightPatch = $patch;
                }

                $this->status = 'submitting';
                $receipt = $this->saveDraft()->handle(
                    scope: $scope,
                    viewer: $viewer,
                    patch: $patch,
                    initialDocument: $this->resumeRevision === null ? null : $this->loadServerDraft($scope),
                    lockedValuesByInstance: $this->lockedValuesByInstance,
                    sharedSections: $this->sharedSections,
                    themeDefaultsByBlock: $this->themeDefaultsByBlock,
                );

                if ($simulateNetworkDropAfterWrite) {
                    // Server committed, response lost in transit -> state becomes unknown(k) without marking saved!
                    $this->status = 'unknown';
                    $this->hasUnsavedChanges = true;
                    return;
                }

                $this->resumeRevision = null;
                $this->lastReceipt = $receipt;
                $this->inFlightPatch = null;
                $freshServerDraft = $this->loadServerDraft($scope);
                $this->form = $this->mapper()->toForm(
                    scope: $scope,
                    viewer: $viewer,
                    document: $freshServerDraft,
                    sharedSectionsOverride: $this->sharedSections,
                    lockedOverride: $this->lockedValuesByInstance,
                    pickupSnapshot: $this->resolveSnapshot($scope),
                );
                if ($this->form->kind === NodeKind::Section) {
                    $this->baselineSectionValues = $this->form->sectionValues;
                    if ($this->activeSectionField === null) {
                        $firstKey = array_key_first($this->form->sectionValues);
                        $this->activeSectionField = is_string($firstKey) ? $firstKey : null;
                    }
                }

                // Re-apply any local edits made while the save was in-flight by placement ID!
                if ($this->pendingLocalEdits !== []) {
                    $queued = $this->pendingLocalEdits;
                    $this->pendingLocalEdits = [];
                    foreach ($queued as $edit) {
                        if (($edit['kind'] ?? '') === 'set_page_metadata') {
                            $this->applyPageMetadataToForm($edit['fieldId'], $edit['value']);
                            continue;
                        }
                        $this->applyLocalFieldToForm(
                            (string) $edit['instance'],
                            (string) $edit['fieldId'],
                            $edit['value'],
                            (string) $edit['mode'],
                        );
                    }
                    $this->status = 'changed';
                    $this->hasUnsavedChanges = true;
                } else {
                    $this->status = 'accepted';
                    $this->hasUnsavedChanges = false;
                }

                // Restore focus anchor by stable placement instance ID after save!
                if ($prevFocusInstance !== null && $this->formContainsInstance($prevFocusInstance)) {
                    $this->focusInstance = $prevFocusInstance;
                    $this->focusFieldId = $prevFocusFieldId;
                    $this->focusControl = $prevFocusControl;
                }

                $this->conflictDetails = null;
                $this->fieldErrors = null;
            } catch (ContentException $e) {
                $this->inFlightPatch = null;
                if ($e->httpStatus === 409) {
                    $this->status = 'stale';
                    $this->conflictDetails = [
                        'code' => $e->errorCode,
                        'message' => $e->getMessage(),
                        'errors' => $e->errors,
                    ];
                } elseif ($e->httpStatus === 422) {
                    $this->status = 'field_error';
                    $this->fieldErrors = $e->errors;
                    if (isset($e->errors[0]['field'])) {
                        $parts = explode('.', (string) $e->errors[0]['field'], 2);
                        $this->focusInstance = $parts[0] ?? $this->focusInstance;
                        $this->focusFieldId = $parts[1] ?? $this->focusFieldId;
                    }
                } elseif ($e->httpStatus === 403 || $e->httpStatus === 401) {
                    $this->status = 'denied';
                    $this->form = null;
                    $this->activePreview = null;
                    $this->selectedTarget = null;
                }
                throw $e;
            }
        });
    }

    public function preview(): void
    {
        if ($this->form === null) {
            throw new ContentException('not_mounted', 422, 'EditPage must be mounted before preview.');
        }

        $this->withSite(function (SiteScope $scope, Viewer $viewer): void {
            $draft = $this->loadServerDraft($scope);
            $this->activePreview = $this->issuePreview()->handle(
                scope: $scope,
                viewer: $viewer,
                draftVersion: new DraftVersion(
                    nodeId: $this->nodeId,
                    locale: $this->locale,
                    version: $draft->version,
                    theme: $this->theme,
                    siteAlias: $this->siteAlias,
                ),
                sessionId: $this->sessionId,
                sharedSections: $this->sharedSections,
                lockedValuesByInstance: $this->lockedValuesByInstance,
                themeDefaultsByBlock: $this->themeDefaultsByBlock,
                pickupSnapshot: $this->resolveSnapshot($scope),
            );
            $this->activePane = 'preview';
        });
    }

    public function selectField(string $ref, ?string $origin = null): void
    {
        if ($this->activePreview === null) {
            throw new ContentException('preview_required', 409, 'Preview must be issued before selecting a field.');
        }

        $this->withSite(function (SiteScope $scope, Viewer $viewer) use ($ref, $origin): void {
            $target = $this->resolveSelection()->handle(
                scope: $scope,
                viewer: $viewer,
                selection: new PreviewSelection(
                    ticketToken: $this->activePreview->token,
                    marker: $ref,
                    sessionId: $this->sessionId,
                    origin: $origin,
                ),
            );
            $this->selectedTarget = $target;
            if ($target->matched) {
                $this->focusInstance = $target->instance;
                $this->focusFieldId = $target->fieldId;
                $this->focusControl = "field:{$target->instance}:{$target->fieldId}";
            } else {
                $this->focusFieldId = null;
                $this->focusControl = 'block-list';
            }
        });
    }

    public function render(): View
    {
        return view('content::filament.edit-page', [
            'page' => $this,
            'menuRevisions' => $this->form === null ? $this->menuRevisions() : [],
            'navigationTargets' => $this->form === null ? [] : $this->navigationTargets(),
            'form' => $this->form,
            'status' => $this->status,
            'focusControl' => $this->focusControl,
            'focusInstance' => $this->focusInstance,
            'activePane' => $this->activePane,
            'activePreview' => $this->activePreview,
            'selectedTarget' => $this->selectedTarget,
            'hasUnsavedChanges' => $this->hasUnsavedChanges,
            'impactSummary' => $this->impactSummary,
            'scopeConfirmed' => $this->scopeConfirmed,
            'announcements' => $this->announcements,
        ]);
    }

    public function renderView(): string
    {
        return $this->render()->render();
    }

    private function rows(): DocumentRows
    {
        return $this->rows ??= app(DocumentRows::class);
    }

    private function mapper(): PageDraftMapper
    {
        return $this->mapper ??= app(PageDraftMapper::class);
    }

    private function saveDraft(): SaveDraft
    {
        return $this->saveDraft ??= app(SaveDraft::class);
    }

    private function issuePreview(): IssuePreview
    {
        return $this->issuePreview ??= app(IssuePreview::class);
    }

    private function resolveSelection(): ResolveSelection
    {
        return $this->resolveSelection ??= app(ResolveSelection::class);
    }

    private function authorizer(): ContentAuthorizer
    {
        return $this->authorizer ??= app(ContentAuthorizer::class);
    }

    private function impactPreview(): ImpactPreview
    {
        return $this->impactPreview ??= app(ImpactPreview::class);
    }

    private function resolveSnapshot(SiteScope $scope): ?RecordSnapshot
    {
        if ($this->pickupSnapshot !== null) {
            return $this->pickupSnapshot;
        }
        if (function_exists('app') && app()->bound(RecordSnapshot::class)) {
            $bound = app(RecordSnapshot::class);
            if ($bound instanceof RecordSnapshot && $bound->installationId === $scope->installationId && $bound->siteId === $scope->siteId) {
                return $bound;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $beforeValues
     * @param array<string, mixed> $afterValues
     * @param ?list<DraftDocument> $pagesOverride
     * @return array<string, mixed>
     */
    private function calculateSectionImpact(
        SiteScope $scope,
        string $sectionId,
        string $field,
        array $beforeValues,
        array $afterValues,
        ?array $pagesOverride = null,
    ): array {
        $pages = $pagesOverride ?? $this->rows()->readActivePageDrafts($scope, $this->locale);
        $accepts = static fn (mixed $v): bool => $field === 'limit'
            ? (is_int($v) && $v >= 1 && $v <= 12)
            : ($v !== null);

        return $this->impactPreview()->compareSharedSection(
            sectionId: $sectionId,
            field: $field,
            pages: $pages,
            beforeSectionValues: $beforeValues,
            afterSectionValues: $afterValues,
            accepts: $accepts,
            lockedValuesByInstance: $this->lockedValuesByInstance,
            themeDefaults: $this->themeDefaultsByBlock['studio.pickup-points'] ?? [],
        );
    }

    /**
     * @param array<string, mixed> $summary
     * @return array<string, mixed>
     */
    private function comparableImpact(array $summary): array
    {
        return [
            'section' => (string) ($summary['section'] ?? ''),
            'field' => (string) ($summary['field'] ?? ''),
            'connectedPages' => array_values($summary['connectedPages'] ?? []),
            'changedPages' => array_values($summary['changedPages'] ?? []),
            'exceptions' => array_values($summary['exceptions'] ?? []),
            'detachedCopies' => array_values($summary['detachedCopies'] ?? []),
            'effectiveByPage' => $summary['effectiveByPage'] ?? [],
            'effectiveByPlacement' => $summary['effectiveByPlacement'] ?? [],
            'affectedPlacements' => array_values($summary['affectedPlacements'] ?? []),
        ];
    }

    /** @param callable(SiteScope, Viewer): void $work */
    private function withSite(callable $work): void
    {
        if (app()->bound(SiteScope::class) && app()->bound(Viewer::class)) {
            $scope = app(SiteScope::class);
            request()->attributes->set('content.resolved_site', $scope->siteId);
            $work($scope, app(Viewer::class));
            return;
        }

        $resolvedSiteId = null;
        request()->attributes->set('content.resolved_site', null);
        try {
            $scope = app(ResolveSite::class)->handle(SiteInput::http(request()));
            $resolvedSiteId = $scope->siteId;
            request()->attributes->set('content.resolved_site', $resolvedSiteId);

            $user = auth()->user();
            if (!$user instanceof SiteUser) {
                throw new ContentException('authentication_required', 401, 'Authentication required.', meta: ['site' => $resolvedSiteId]);
            }

            $viewer = Viewer::authenticated($scope);
            app(SiteExecution::class)->run($scope, $viewer, static fn () => $work($scope, $viewer));
        } catch (Denied $e) {
            $status = $e->getCode() ?: 403;
            $code = match ($status) {
                401 => 'authentication_required',
                404 => 'hidden',
                409 => 'conflict',
                422 => 'invalid_input',
                default => 'forbidden',
            };
            throw new ContentException(
                errorCode: $code,
                httpStatus: $status,
                message: $e->getMessage() ?: $code,
                meta: ['site' => $resolvedSiteId],
                previous: $e,
            );
        }
    }

    private function loadServerDraft(SiteScope $scope): DraftDocument
    {
        if ($this->resumeRevision !== null) {
            return $this->rows()->read($scope, new RevisionKey(
                new DocumentKey($scope, $this->nodeId, $this->locale), $this->resumeRevision,
            ))->toDraftDocument();
        }
        $draft = $this->rows()->readDraft($scope, new DocumentKey($scope, $this->nodeId, $this->locale));
        if ($draft === null) {
            throw new ContentException('hidden', 404, "Draft '{$this->nodeId}' not found.");
        }
        return $draft;
    }

    private function applyLocalFieldToForm(string $instance, string $fieldId, mixed $value, string $mode): void
    {
        if ($this->form === null) {
            return;
        }
        $slots = $this->form->slots;
        $found = false;
        foreach ($slots as $slotName => &$items) {
            foreach ($items as &$item) {
                if (($item['instance'] ?? null) === $instance) {
                    $item['fields'][$fieldId] = [
                        'mode' => $mode,
                        'value' => $mode === 'explicit_null' || $mode === 'reset' ? null : $value,
                        'dirty' => true,
                        'origin' => $item['fields'][$fieldId]['origin'] ?? [],
                    ];
                    $found = true;
                    break 2;
                }
            }
        }
        unset($items, $item);

        if (!$found) {
            throw new ContentException('unknown_instance', 422, "Placement '{$instance}' not found in form.");
        }
        $this->form = $this->form->withSlots($slots);
    }

    private function normalizeUiFieldValue(string $instance, string $fieldId, mixed $value, string $mode): mixed
    {
        if ($mode !== 'local' || !is_string($value) || $this->form === null) {
            return $value;
        }
        foreach ($this->form->slots as $items) {
            foreach ($items as $item) {
                if (($item['instance'] ?? null) === $instance) {
                    $existing = $item['fields'][$fieldId]['value'] ?? null;
                    if (is_int($existing) && preg_match('/^-?[0-9]+$/', $value) === 1) {
                        return (int) $value;
                    }
                    break 2;
                }
            }
        }
        return $value;
    }

    private function formContainsInstance(string $instance): bool
    {
        if ($this->form === null) {
            return false;
        }
        foreach ($this->form->slots as $items) {
            foreach ($items as $item) {
                if (($item['instance'] ?? null) === $instance) {
                    return true;
                }
            }
        }
        return false;
    }

    private function setInitialFocus(): void
    {
        if ($this->form === null) {
            return;
        }
        if ($this->form->kind === NodeKind::Section && $this->form->sectionValues !== []) {
            $firstField = (string) array_key_first($this->form->sectionValues);
            $this->focusInstance = null;
            $this->focusFieldId = $firstField;
            $this->focusControl = "section:{$this->nodeId}:{$firstField}";
            return;
        }
        foreach ($this->form->slots as $items) {
            if ($items !== []) {
                $this->focusInstance = (string) $items[0]['instance'];
                $this->focusFieldId = null;
                $this->focusControl = 'block:'.$this->focusInstance;
                return;
            }
        }
        $this->focusInstance = null;
        $this->focusFieldId = null;
        $this->focusControl = 'add-block';
    }
}
