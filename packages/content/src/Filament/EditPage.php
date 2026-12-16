<?php

declare(strict_types=1);

namespace FlexCMS\Content\Filament;

use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\Editing\DraftReceipt;
use FlexCMS\Content\Editing\FormState;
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
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/**
 * Thin Filament / Livewire editor panel adapter owned by CMS Content.
 *
 * Boundaries (S):
 * - Re-resolves SiteScope and Viewer on EVERY action (mount, save, preview, selectField).
 * - Holds only safe DTOs (FormState, DraftReceipt, PreviewTicket, FieldTarget), never Eloquent models.
 * - Never instantiates Publication from its constructor.
 * - Serializes saves with explicit state machine: loaded -> changed -> submitting -> accepted|unknown|stale|field_error|denied.
 * - Tracks keyboard focus anchor (instance + fieldId / add-block) across reorder, delete, and narrow-screen preview toggles.
 */
final class EditPage
{
    public string $nodeId = '';
    public string $locale = 'ru';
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

    // Keyboard & narrow-screen focus protocol
    public ?string $focusInstance = null;
    public ?string $focusFieldId = null;
    public string $focusControl = 'add-block';
    public string $activePane = 'form'; // form|preview
    public bool $hasUnsavedChanges = false;
    /** @var list<string> */
    public array $announcements = [];

    // Serialized in-flight save state
    private ?DraftPatch $inFlightPatch = null;
    /** @var list<array<string, mixed>> */
    private array $pendingLocalEdits = [];
    /** @var array<string, array<string, mixed>> */
    private array $sharedSections = [];
    /** @var array<string, array<string, mixed>> */
    private array $lockedValuesByInstance = [];
    /** @var array<string, array<string, mixed>> */
    private array $themeDefaultsByBlock = [];

    public function __construct(
        private readonly DocumentRows $rows,
        private readonly PageDraftMapper $mapper,
        private readonly SaveDraft $saveDraft,
        private readonly IssuePreview $issuePreview,
        private readonly ResolveSelection $resolveSelection,
        private readonly ContentAuthorizer $authorizer = new ContentAuthorizer(),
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
    ): void {
        $this->sessionId = $sessionId;
        $this->theme = $theme;
        $this->siteAlias = $siteAlias;
        $this->sharedSections = $sharedSections;
        $this->lockedValuesByInstance = $lockedValuesByInstance;
        $this->themeDefaultsByBlock = $themeDefaultsByBlock;
    }

    public function mount(string $nodeId, string $locale = 'ru'): void
    {
        $this->nodeId = $nodeId;
        $this->locale = $locale;

        $this->withSite(function (SiteScope $scope, Viewer $viewer): void {
            $this->authorizer->assertAllowed($scope, $viewer, 'preview', $this->nodeId);
            $draft = $this->loadServerDraft($scope);
            $this->form = $this->mapper->toForm(
                scope: $scope,
                viewer: $viewer,
                document: $draft,
                sharedSectionsOverride: $this->sharedSections,
                lockedOverride: $this->lockedValuesByInstance,
            );
            $this->status = 'loaded';
            $this->hasUnsavedChanges = false;
            $this->conflictDetails = null;
            $this->fieldErrors = null;
            $this->setInitialFocus();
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

        if ($this->status === 'submitting' || $this->status === 'unknown') {
            $this->pendingLocalEdits[] = [
                'kind' => 'set_field',
                'instance' => $instance,
                'fieldId' => $fieldId,
                'value' => $value,
                'mode' => $mode,
            ];
            $this->hasUnsavedChanges = true;
            return;
        }

        $this->applyLocalFieldToForm($instance, $fieldId, $value, $mode);
        $this->focusInstance = $instance;
        $this->focusFieldId = $fieldId;
        $this->focusControl = "field:{$instance}:{$fieldId}";
        $this->status = 'changed';
        $this->hasUnsavedChanges = true;
    }

    public function resetField(string $instance, string $fieldId): void
    {
        $this->setLocalField($instance, $fieldId, null, 'reset');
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
     * Discards unsaved local changes by reloading the server draft.
     */
    public function discardUnsaved(): void
    {
        $this->pendingLocalEdits = [];
        $this->inFlightPatch = null;
        $this->mount($this->nodeId, $this->locale);
    }

    /**
     * Saves changes to the server through PageDraftMapper + SaveDraft.
     * Supports simulated network timeout after write (unknown(k) -> retry with same operationKey).
     */
    public function save(?string $operationKey = null, bool $simulateNetworkDropAfterWrite = false): void
    {
        if ($this->form === null) {
            throw new ContentException('not_mounted', 422, 'EditPage must be mounted before save.');
        }

        $this->withSite(function (SiteScope $scope, Viewer $viewer) use ($operationKey, $simulateNetworkDropAfterWrite): void {
            try {
                // If retrying an unknown(k) timeout, re-send the EXACT same in-flight patch & key!
                if ($this->status === 'unknown' && $this->inFlightPatch !== null) {
                    $patch = $this->inFlightPatch;
                } else {
                    $base = $this->loadServerDraft($scope);
                    $patch = $this->mapper->patch(
                        scope: $scope,
                        viewer: $viewer,
                        form: $this->form,
                        base: $base,
                        operationKey: $operationKey ?? ('panel-'.bin2hex(random_bytes(8))),
                        sharedSectionsOverride: $this->sharedSections,
                        lockedOverride: $this->lockedValuesByInstance,
                    );
                    if ($patch->isEmpty()) {
                        $this->status = 'loaded';
                        $this->hasUnsavedChanges = false;
                        return;
                    }
                    $this->inFlightPatch = $patch;
                }

                $this->status = 'submitting';
                $receipt = $this->saveDraft->handle(
                    scope: $scope,
                    viewer: $viewer,
                    patch: $patch,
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

                $this->lastReceipt = $receipt;
                $this->inFlightPatch = null;
                $freshServerDraft = $this->loadServerDraft($scope);
                $this->form = $this->mapper->toForm(
                    scope: $scope,
                    viewer: $viewer,
                    document: $freshServerDraft,
                    sharedSectionsOverride: $this->sharedSections,
                    lockedOverride: $this->lockedValuesByInstance,
                );

                // Re-apply any local edits made while the save was in-flight by placement ID!
                if ($this->pendingLocalEdits !== []) {
                    $queued = $this->pendingLocalEdits;
                    $this->pendingLocalEdits = [];
                    foreach ($queued as $edit) {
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
            $this->activePreview = $this->issuePreview->handle(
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
            );
        });
    }

    public function selectField(string $ref, ?string $origin = null): void
    {
        if ($this->activePreview === null) {
            throw new ContentException('preview_required', 409, 'Preview must be issued before selecting a field.');
        }

        $this->withSite(function (SiteScope $scope, Viewer $viewer) use ($ref, $origin): void {
            $target = $this->resolveSelection->handle(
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

    public function renderView(): string
    {
        return view('content::filament.edit-page', [
            'page' => $this,
            'form' => $this->form,
            'status' => $this->status,
            'focusControl' => $this->focusControl,
            'activePane' => $this->activePane,
            'selectedTarget' => $this->selectedTarget,
            'hasUnsavedChanges' => $this->hasUnsavedChanges,
        ])->render();
    }

    /** @param callable(SiteScope, Viewer): void $work */
    private function withSite(callable $work): void
    {
        if (app()->bound(SiteScope::class) && app()->bound(Viewer::class)) {
            $work(app(SiteScope::class), app(Viewer::class));
            return;
        }

        $scope = app(ResolveSite::class)->handle(SiteInput::http(request()));
        $viewer = Viewer::authenticated($scope);
        app(SiteExecution::class)->run($scope, $viewer, static fn () => $work($scope, $viewer));
    }

    private function loadServerDraft(SiteScope $scope): DraftDocument
    {
        $draft = $this->rows->readDraft($scope, new DocumentKey($scope, $this->nodeId, $this->locale));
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

    private function setInitialFocus(): void
    {
        if ($this->form === null) {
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
