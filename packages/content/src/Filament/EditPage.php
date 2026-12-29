<?php

declare(strict_types=1);

namespace FlexCMS\Content\Filament;

use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Editing\BlockPalette;
use FlexCMS\Content\Editing\BlockTreeController;
use FlexCMS\Content\Editing\ConflictResolutionController;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\Editing\DraftReceipt;
use FlexCMS\Content\Editing\DraftSaveCoordinator;
use FlexCMS\Content\Editing\FormState;
use FlexCMS\Content\Editing\ImpactPreview;
use FlexCMS\Content\Editing\InspectorSelectionController;
use FlexCMS\Content\Editing\MediaPickerController;
use FlexCMS\Content\Editing\PageDraftMapper;
use FlexCMS\Content\Editing\PageMetadataController;
use FlexCMS\Content\Editing\SharedSectionImpactController;
use FlexCMS\Content\Editing\SharedSections;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Internal\ContentAuthorizer;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Content\Preview\FieldTarget;
use FlexCMS\Content\Preview\IssuePreview;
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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Thin Livewire editor coordinator owned by CMS Content.
 * Delegates block tree, media picker, page metadata, shared-section impact,
 * conflict resolution, inspector selection, and save flows to Editing\* controllers.
 */
final class EditPage extends Component
{
    use WithFileUploads;

    /** @var ?array{0: string, 1: string} */
    #[Locked]
    public ?array $imageTarget = null;

    /** @var UploadedFile|null */
    public $mediaFile;

    public string $imageAlt = '';

    public bool $imageDecorative = false;

    #[Locked]
    public ?string $reviewedImage = null;

    #[Locked]
    public ?string $imageAfter = null;

    #[Locked]
    public ?string $uploadedImage = null;

    #[Locked]
    public string $nodeId = '';

    #[Locked]
    public string $locale = 'ru';

    #[Locked]
    public ?int $resumeRevision = null;

    public string $theme = 'agency';

    public ?string $siteAlias = null;

    public string $status = 'idle'; // idle|loaded|changed|submitting|accepted|unknown|stale|field_error|denied

    #[Locked]
    public ?FormState $form = null;

    public ?DraftReceipt $lastReceipt = null;

    public ?PreviewTicket $activePreview = null;

    public ?FieldTarget $selectedTarget = null;

    #[Locked]
    public ?string $selectedMarker = null;

    #[Locked]
    public ?string $selectedOrigin = null;

    /** @var array<string, string> */
    #[Locked]
    public array $selectionChoices = [];

    /** @var ?array<string, mixed> */
    #[Locked]
    public ?array $selectedEdit = null;

    public string $selectionValue = '';

    #[Locked]
    public string $draftBase = '';

    #[Locked]
    public string $editorBinding = '';

    /** @var ?array<string, mixed> */
    #[Locked]
    public ?array $conflictDetails = null;

    /** @var ?list<array<string, mixed>> */
    public ?array $fieldErrors = null;

    /** @var array<string, mixed> */
    public array $baselineSectionValues = [];

    public ?string $activeSectionField = null;

    /** @var ?array<string, mixed> */
    public ?array $impactSummary = null;

    public bool $scopeConfirmed = false;

    /** @var ?array<string, mixed> */
    public ?array $confirmedScopePayload = null;

    public ?string $focusInstance = null;

    public ?string $focusFieldId = null;

    public string $focusControl = 'add-block';

    public string $activePane = 'form';

    public bool $hasUnsavedChanges = false;

    /** @var list<string> */
    public array $announcements = [];

    /** @var array<string, array<string, mixed>> */
    #[Locked]
    public array $sharedSections = [];

    /** @var array<string, array<string, mixed>> */
    #[Locked]
    public array $lockedValuesByInstance = [];

    /** @var array<string, array<string, mixed>> */
    #[Locked]
    public array $themeDefaultsByBlock = [];

    private ?DraftPatch $inFlightPatch = null;

    /** @var list<array<string, mixed>> */
    private array $pendingLocalEdits = [];

    /** @var array<string, object> */
    private array $collectionSnapshots = [];

    /** @var ?array<string, mixed> */
    private ?array $impactBeforeValues = null;

    /** @var ?array<string, mixed> */
    private ?array $impactAfterValues = null;

    /** @var ?list<DraftDocument> */
    private ?array $impactPagesOverride = null;

    // Per-render-cycle memo caches (reset on render/hydrate/mutations).
    /** @var array<string, array<string, array<string, mixed>>> */
    private array $memoBlockPalettes = [];

    /** @var array<string, array{items: list<array{fileId: string, version: int, thumbnail: ?string}>, next: ?string}> */
    private array $memoImageSourcePages = [];

    /** @var ?array<string, array<string, mixed>> */
    private ?array $memoAvailableSections = null;

    private ?bool $memoCanManageImages = null;

    public function __construct(
        private ?DocumentRows $rows = null, private ?PageDraftMapper $mapper = null,
        private ?SaveDraft $saveDraft = null, private ?IssuePreview $issuePreview = null,
        private ?ResolveSelection $resolveSelection = null, private ?ContentAuthorizer $authorizer = null,
        private ?ImpactPreview $impactPreview = null, private ?BlockTreeController $blocks = null,
        private ?MediaPickerController $media = null, private ?PageMetadataController $metadata = null,
        private ?SharedSectionImpactController $impact = null, private ?ConflictResolutionController $conflicts = null,
        private ?InspectorSelectionController $inspector = null, private ?DraftSaveCoordinator $saver = null,
    ) {}

    /**
     * @param  array<string, array<string, mixed>>  $sharedSections
     * @param  array<string, array<string, mixed>>  $lockedValuesByInstance
     * @param  array<string, array<string, mixed>>  $themeDefaultsByBlock
     */
    public function configureContext(
        string $sessionId, string $theme = 'agency', ?string $siteAlias = null,
        array $sharedSections = [], array $lockedValuesByInstance = [], array $themeDefaultsByBlock = [], ?object $pickupSnapshot = null,
    ): void {
        if ($this->nodeId !== '') {
            throw new ContentException('forbidden', 403, 'Editor context is already configured.');
        }
        $this->theme = $theme;
        $this->siteAlias = $siteAlias;
        $this->sharedSections = $sharedSections;
        $this->lockedValuesByInstance = $lockedValuesByInstance;
        $this->themeDefaultsByBlock = $themeDefaultsByBlock;
        if ($pickupSnapshot !== null) {
            $this->collectionSnapshots['default'] = $pickupSnapshot;
        }
    }

    public function mount(string $nodeId, string $locale = 'ru', string $theme = '', ?string $siteAlias = null): void
    {
        $this->nodeId = $nodeId;
        $this->locale = $locale;
        if ($theme !== '') {
            $this->theme = $theme;
        }
        if ($siteAlias !== null) {
            $this->siteAlias = $siteAlias;
        }
        $this->resetRenderMemo();
        $this->withSite(function (SiteScope $scope, Viewer $viewer): void {
            $principal = $this->authorizer()->assertAllowed($scope, $viewer, 'preview', $this->nodeId);
            $this->editorBinding = $this->binding($scope, $principal);
            if (! $this->rows()->readDraft($scope, new DocumentKey($scope, $this->nodeId, $this->locale)) instanceof DraftDocument
                && ($this->rows()->findNode($scope, $this->nodeId)['kind'] ?? null) === NodeKind::Menu) {
                $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId);
                $this->form = null;

                return;
            }
            $draft = $this->loadServerDraft($scope);
            $this->sharedSections = array_replace($this->sharedSections, app(SharedSections::class)->all($scope, $viewer, $this->locale));
            $form = $this->mapper()->toForm($scope, $viewer, $draft, sharedSectionsOverride: $this->sharedSections, lockedOverride: $this->lockedValuesByInstance, pickupSnapshot: $this->collectionSnapshots['default'] ?? null);
            $this->form = $form;
            $this->draftBase = Crypt::encryptString($draft->canonicalJson());
            $this->status = 'loaded';
            $this->hasUnsavedChanges = false;
            $this->conflictDetails = null;
            $this->fieldErrors = null;
            $this->resetImpactState();
            $this->baselineSectionValues = $form->kind === NodeKind::Section ? $form->sectionValues : [];
            $firstKey = $form->kind === NodeKind::Section ? array_key_first($form->sectionValues) : null;
            $this->activeSectionField = is_string($firstKey) ? $firstKey : null;
            $this->blocks()->setInitialFocus($this);
        });
    }

    public function hydrate(): void
    {
        $this->resetRenderMemo();
        $this->withSite(function (SiteScope $scope, Viewer $viewer): void {
            $principal = $this->authorizer()->assertAllowed($scope, $viewer, 'preview', $this->nodeId);
            if ($this->editorBinding !== $this->binding($scope, $principal)) {
                throw new ContentException('hidden', 404, 'Editor is unavailable.');
            }
            if (isset($this->conflictDetails['fields'])) {
                $this->conflicts()->assertConflictAccess($this, $scope, $viewer, $this->authorizer(), $this->binding(...));
            }
        });
    }

    public function openImagePicker(string $instance, string $fieldId): void
    {
        $this->resetRenderMemo();
        $this->withAllowed('write', fn () => $this->media()->openImagePicker($this, $instance, $fieldId));
    }

    /** @return list<array{fileId: string, version: int, thumbnail: ?string}> */
    public function imageSources(): array
    {
        return $this->imageSourcePage()['items'];
    }

    /** @return array{items: list<array{fileId: string, version: int, thumbnail: ?string}>, next: ?string} */
    public function imageSourcePage(): array
    {
        $key = $this->imageAfter ?? '__first__';
        if (array_key_exists($key, $this->memoImageSourcePages)) {
            return $this->memoImageSourcePages[$key];
        }
        $out = ['items' => [], 'next' => null];
        $this->withAllowed('write', function (SiteScope $s, Viewer $v) use (&$out): void {
            $out = $this->media()->imageSourcePage($this, $s, $v);
        });

        return $this->memoImageSourcePages[$key] = $out;
    }

    public function nextImages(): void
    {
        $this->imageAfter = $this->imageSourcePage()['next'] ?? $this->imageAfter;
        $this->resetRenderMemo();
    }

    public function firstImages(): void
    {
        $this->withAllowed('write', function (): void {
            $this->imageAfter = null;
            $this->resetRenderMemo();
        });
    }

    public function canManageImages(): bool
    {
        if ($this->memoCanManageImages !== null) {
            return $this->memoCanManageImages;
        }
        $ok = false;
        $this->withSite(function (SiteScope $s, Viewer $v) use (&$ok): void {
            $ok = $this->authorizer()->can($s, $v, 'publish', $this->nodeId);
        });

        return $this->memoCanManageImages = $ok;
    }

    /** @return list<object> */
    public function prepareImages(int $revision): array
    {
        $grants = [];
        $this->withAllowed('publish', function (SiteScope $s, Viewer $v) use ($revision, &$grants): void {
            $grants = $this->media()->prepareImages($s, $v, $this->nodeId, $this->locale, $revision);
        });

        return $grants;
    }

    public function chooseImage(string $fileId): void
    {
        $this->withAllowed('write', fn (SiteScope $s, Viewer $v) => $this->media()->chooseImage($this, $s, $v, $fileId));
    }

    public function uploadImage(): void
    {
        $this->resetRenderMemo();
        $this->withAllowed('write', fn (SiteScope $s, Viewer $v) => $this->media()->uploadImage($this, $s, $v));
    }

    public function reviewImageUses(string $fileId): void
    {
        $this->withSite(fn (SiteScope $s, Viewer $v) => $this->media()->reviewImageUses($this, $s, $v, $fileId));
    }

    public function revokeImageUse(string $grantId, bool $sourceWide = false): void
    {
        $this->resetRenderMemo();
        $this->withAllowed('publish', fn (SiteScope $s, Viewer $v) => $this->media()->revokeImageUse($this, $s, $v, $grantId, $sourceWide));
    }

    /** @return list<array<string, mixed>> */
    public function reviewedImageUses(): array
    {
        if ($this->reviewedImage === null) {
            return [];
        }
        $uses = [];
        $this->withSite(function (SiteScope $s, Viewer $v) use (&$uses): void {
            $uses = $this->media()->reviewedImageUses($this, $s, $v);
        });

        return $uses;
    }

    /** @return array<string, array<string, mixed>> */
    public function blockPalette(string $slotName): array
    {
        if (array_key_exists($slotName, $this->memoBlockPalettes)) {
            return $this->memoBlockPalettes[$slotName];
        }
        $palette = [];
        $this->withSite(function (SiteScope $s, Viewer $v) use ($slotName, &$palette): void {
            if ($this->authorizer()->can($s, $v, 'write', $this->nodeId) && $this->form?->kind === NodeKind::Page && isset($this->form->slots[$slotName])) {
                $palette = app(BlockPalette::class)->forSlot($slotName);
            }
        });

        return $this->memoBlockPalettes[$slotName] = $palette;
    }

    /** @return array<string, array<string, mixed>> */
    public function availableSections(): array
    {
        if ($this->memoAvailableSections !== null) {
            return $this->memoAvailableSections;
        }
        $sections = [];
        $this->withSite(function (SiteScope $s, Viewer $v) use (&$sections): void {
            if ($this->authorizer()->can($s, $v, 'write', $this->nodeId)) {
                $sections = app(SharedSections::class)->all($s, $v, $this->locale);
            }
        });

        return $this->memoAvailableSections = $sections;
    }

    public function setLocalField(string $instance, string $fieldId, mixed $value, string $mode = 'local'): void
    {
        $this->withAllowed('write', function () use ($instance, $fieldId, $value, $mode): void {
            if (($queued = $this->blocks()->setLocalField($this, $instance, $fieldId, $value, $mode)) !== null) {
                $this->pendingLocalEdits[] = $queued;
            }
        });
    }

    public function resetField(string $instance, string $fieldId): void
    {
        $this->setLocalField($instance, $fieldId, null, 'reset');
    }

    public function setVariant(string $slotName, string $instance, ?string $variant): void
    {
        $this->withAllowed('write', fn () => $this->blocks()->setVariant($this, $slotName, $instance, $variant));
    }

    public function addBlock(string $slotName, string $type, ?string $sectionId = null): void
    {
        $this->withAllowed('write', fn (SiteScope $s, Viewer $v) => $this->blocks()->addBlock($this, $s, $v, $this->loadServerDraft($s), $slotName, $type, $sectionId));
    }

    public function setLinkField(string $instance, string $fieldId, string $part, string $value): void
    {
        $this->withAllowed('write', fn () => $this->blocks()->setLinkField($this, $instance, $fieldId, $part, $value));
    }

    public function detachBlock(string $slotName, string $instance): void
    {
        $this->withAllowed('write', fn () => $this->blocks()->detachBlock($this, $slotName, $instance));
    }

    public function createSharedSection(string $slotName, string $instance): void
    {
        $this->resetRenderMemo();
        $this->withAllowed('section_write', fn (SiteScope $s, Viewer $v) => $this->blocks()->createSharedSection($this, $s, $v, $this->authorizer(), $this->rows(), $this->mapper(), $this->saveDraft(), $this->loadServerDraft($s), $slotName, $instance));
    }

    public function copyBlock(string $slotName, string $instance): void
    {
        $this->withAllowed('write', fn (SiteScope $s) => $this->blocks()->copyBlock($this, $this->loadServerDraft($s), $slotName, $instance));
    }

    public function moveBlock(string $slotName, string $instance, int $delta): void
    {
        $this->withAllowed('write', fn () => $this->blocks()->moveBlock($this, $slotName, $instance, $delta));
    }

    public function removeBlock(string $slotName, string $instance): void
    {
        $this->withAllowed('write', fn () => $this->blocks()->removeBlock($this, $slotName, $instance));
    }

    public function setSectionField(string $fieldId, mixed $value): void
    {
        $this->withSite(function (SiteScope $s, Viewer $v) use ($fieldId, $value): void {
            $this->authorizer()->assertAllowed($s, $v, 'section_write', $this->nodeId, $fieldId);
            $this->impact()->setSectionField($this, $fieldId, $value);
            $this->resetImpactState();
        });
    }

    /**
     * @param  ?array<string, mixed>  $beforeSectionValues
     * @param  ?array<string, mixed>  $afterSectionValues
     * @param  ?list<DraftDocument>  $pagesOverride
     * @return array<string, mixed>
     */
    public function computeSectionImpact(?string $sectionId = null, ?string $field = null, ?array $beforeSectionValues = null, ?array $afterSectionValues = null, ?array $pagesOverride = null): array
    {
        [$targetSectionId, $targetField] = $this->impact()->resolveTarget($this, $sectionId, $field);
        $result = [];
        $this->withSite(function (SiteScope $s, Viewer $v) use ($targetSectionId, $targetField, $beforeSectionValues, $afterSectionValues, $pagesOverride, &$result): void {
            $computed = $this->impact()->computeSectionImpact($this, $s, $v, $this->authorizer(), $this->rows(), $this->impactPreview(), $targetSectionId, $targetField, $beforeSectionValues, $afterSectionValues, $pagesOverride);
            [$this->impactBeforeValues, $this->impactAfterValues, $this->impactPagesOverride, $result] = [$computed['before'], $computed['after'], $computed['pagesOverride'], $computed['result']];
        });

        return $result;
    }

    public function confirmScope(): void
    {
        $this->withSite(function (SiteScope $s, Viewer $v): void {
            $u = $this->impact()->confirmScope($this, $s, $v, $this->authorizer(), $this->rows(), $this->impactPreview(), $this->impactBeforeValues, $this->impactAfterValues, $this->impactPagesOverride);
            [$this->impactBeforeValues, $this->impactAfterValues, $this->impactPagesOverride] = [$u['before'], $u['after'], $u['pagesOverride']];
        });
    }

    public function switchPane(string $pane): void
    {
        if (! in_array($pane, ['form', 'preview'], true)) {
            throw new ContentException('invalid_pane', 422, "Unsupported pane '{$pane}'.");
        }
        $this->activePane = $pane;
        if ($pane === 'form' && $this->focusInstance !== null) {
            $this->focusControl = $this->focusFieldId !== null ? "field:{$this->focusInstance}:{$this->focusFieldId}" : "block:{$this->focusInstance}";
        }
    }

    public function discardUnsaved(): void
    {
        $this->pendingLocalEdits = [];
        $this->inFlightPatch = null;
        $this->mount($this->nodeId, $this->locale);
    }

    public function chooseHome(): void
    {
        $this->setPageMetadata('parentId', null);
        $this->setPageMetadata('slug', 'home');
    }

    public function addMenuItem(): void
    {
        $this->withAllowed('write', fn () => $this->metadata()->addMenuItem($this));
    }

    public function setMenuItem(int $index, string $field, string $value): void
    {
        $this->withAllowed('write', fn () => $this->metadata()->setMenuItem($this, $index, $field, $value));
    }

    public function moveMenuItem(int $index, int $direction): void
    {
        $this->withAllowed('write', fn () => $this->metadata()->moveMenuItem($this, $index, $direction));
    }

    public function removeMenuItem(int $index): void
    {
        $this->withAllowed('write', fn () => $this->metadata()->removeMenuItem($this, $index));
    }

    public function setPageMetadata(string $field, mixed $value): void
    {
        $this->withAllowed('write', function () use ($field, $value): void {
            if (($queued = $this->metadata()->setPageMetadata($this, $field, $value)) !== null) {
                $this->pendingLocalEdits[] = $queued;
            }
        });
    }

    public function openMenu(): void
    {
        $this->withSite(function (SiteScope $s, Viewer $v): void {
            $this->authorizer()->assertAllowed($s, $v, 'write', 'main-menu');
            $this->redirect($this->metadata()->openMenu($s, $v, $this->locale));
        });
    }

    public function selectMenuRevision(int $revision): void
    {
        $this->withAllowed('write', function (SiteScope $s, Viewer $v) use ($revision): void {
            $this->metadata()->selectMenuRevision($this, $s, $v, $this->rows(), $this->mapper(), $revision);
            $this->inFlightPatch = null;
        });
    }

    public function discardDraft(): void
    {
        $this->withAllowed('write', function (SiteScope $s, Viewer $v): void {
            if (! $this->form instanceof FormState || $this->form->expectedVersion < 1) {
                throw new ContentException('stale_draft', 409, 'No active draft.');
            }
            $this->saveDraft()->discardDraft($s, $v, new DocumentKey($s, $this->nodeId, $this->locale), $this->form->expectedVersion);
            $this->form = null;
            $this->resumeRevision = null;
            $this->activePreview = null;
            $this->inFlightPatch = null;
            $this->pendingLocalEdits = [];
            $this->hasUnsavedChanges = false;
            $this->redirect('/admin');
        });
    }

    #[On('content-editor-save')]
    public function handleExternalSave(string $nodeId = '', string $locale = ''): void
    {
        if (($nodeId !== '' && $nodeId !== $this->nodeId) || ($locale !== '' && $locale !== $this->locale)) {
            return;
        }
        $this->save();
    }

    #[On('content-editor-preview')]
    public function handleExternalPreview(string $nodeId = '', string $locale = ''): void
    {
        if (($nodeId !== '' && $nodeId !== $this->nodeId) || ($locale !== '' && $locale !== $this->locale)) {
            return;
        }
        $this->preview();
    }

    /** Saves a sparse DraftPatch, retaining the exact in-flight command for network retries. */
    public function save(?string $operationKey = null): void
    {
        if (! $this->form instanceof FormState) {
            throw new ContentException('not_mounted', 422, 'EditPage must be mounted before save.');
        }
        $this->resetRenderMemo();
        [$prevInst, $prevField, $prevCtrl] = [$this->focusInstance, $this->focusFieldId, $this->focusControl];
        $this->withSite(fn (SiteScope $s, Viewer $v) => $this->saver()->save(
            $this, $s, $v, $this->authorizer(), $this->rows(), $this->mapper(), $this->saveDraft(),
            $this->blocks(), $this->metadata(), $this->conflicts(), $this->loadServerDraft(...),
            $this->originalDraft(...), $this->binding(...), $operationKey, $this->inFlightPatch,
            $this->pendingLocalEdits, $this->collectionSnapshots['default'] ?? null, $prevInst, $prevField, $prevCtrl,
        ));
    }

    public function chooseConflict(int $index, string $choice): void
    {
        $this->withSite(fn (SiteScope $s, Viewer $v) => $this->conflicts()->chooseConflict($this, $s, $v, $this->authorizer(), $this->rows(), $this->mapper(), $this->impactPreview(), $this->loadServerDraft(...), $this->binding(...), $index, $choice));
    }

    public function confirmConflict(string $reviewKey): void
    {
        $this->withSite(fn (SiteScope $s, Viewer $v) => $this->conflicts()->confirmConflict($this, $s, $v, $this->authorizer(), $this->rows(), $this->mapper(), $this->saveDraft(), $this->impactPreview(), $this->loadServerDraft(...), $this->binding(...), $reviewKey));
    }

    public function cancelSelectedEdit(): void
    {
        $this->inspector()->cancelSelectedEdit($this);
    }

    public function prepareSelectedEdit(bool $shared = false): void
    {
        $this->withSite(fn (SiteScope $s, Viewer $v) => $this->inspector()->prepareSelectedEdit($this, $s, $v, $this->loadServerDraft($s), $this->authorizer(), $this->rows(), $this->resolveSelection(), $this->impactPreview(), $shared));
    }

    public function confirmSelectedEdit(): void
    {
        $this->withSite(fn (SiteScope $s, Viewer $v) => $this->inspector()->confirmSelectedEdit($this, $s, $v, $this->authorizer(), $this->rows(), $this->resolveSelection(), $this->impactPreview(), $this->saveDraft()));
    }

    public function preview(): void
    {
        if (! $this->form instanceof FormState) {
            throw new ContentException('not_mounted', 422, 'EditPage must be mounted before preview.');
        }
        $this->withSite(fn (SiteScope $s, Viewer $v) => $this->inspector()->preview($this, $s, $v, $this->loadServerDraft($s), $this->issuePreview(), $this->resolveSelection(), $this->collectionSnapshots['default'] ?? null));
    }

    public function selectField(string $ref, ?string $origin = null): void
    {
        if (! $this->activePreview instanceof PreviewTicket) {
            throw new ContentException('preview_required', 409, 'Preview must be issued before selecting a field.');
        }
        $this->withSite(fn (SiteScope $s, Viewer $v) => $this->inspector()->selectField($this, $s, $v, $this->resolveSelection(), $ref, $origin));
    }

    public function render(): View
    {
        $this->resetRenderMemo();
        if (isset($this->conflictDetails['fields'])) {
            $this->withSite(fn (SiteScope $s, Viewer $v) => $this->conflicts()->refreshBeforeRender($this, $s, $v, $this->authorizer(), $this->rows(), $this->mapper(), $this->impactPreview(), $this->loadServerDraft(...), $this->binding(...)));
        }
        $menuRevisions = $navigationTargets = [];
        $this->withSite(function (SiteScope $s, Viewer $v) use (&$menuRevisions, &$navigationTargets): void {
            if (! $this->form instanceof FormState) {
                $this->authorizer()->assertAllowed($s, $v, 'write', $this->nodeId);
                $menuRevisions = $this->metadata()->menuRevisions($s, $this->rows(), $this->nodeId, $this->locale);
            } else {
                $navigationTargets = $this->metadata()->navigationTargets($s, $v, $this->locale);
            }
        });

        /** @var view-string $viewName */
        $viewName = 'content::filament.edit-page';

        return view($viewName, [
            'page' => $this, 'menuRevisions' => $menuRevisions, 'navigationTargets' => $navigationTargets,
            'form' => $this->form, 'status' => $this->status, 'focusControl' => $this->focusControl,
            'focusInstance' => $this->focusInstance, 'activePane' => $this->activePane, 'activePreview' => $this->activePreview,
            'selectedTarget' => $this->selectedTarget, 'hasUnsavedChanges' => $this->hasUnsavedChanges,
            'impactSummary' => $this->impactSummary, 'scopeConfirmed' => $this->scopeConfirmed, 'announcements' => $this->announcements,
        ]);
    }

    public function renderView(): string
    {
        return $this->render()->render();
    }

    private function resetRenderMemo(): void
    {
        $this->memoBlockPalettes = $this->memoImageSourcePages = [];
        $this->memoAvailableSections = null;
        $this->memoCanManageImages = null;
    }

    private function resetImpactState(): void
    {
        $this->impactSummary = $this->impactBeforeValues = $this->impactAfterValues = $this->impactPagesOverride = $this->confirmedScopePayload = null;
        $this->scopeConfirmed = false;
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

    private function blocks(): BlockTreeController
    {
        return $this->blocks ??= new BlockTreeController;
    }

    private function media(): MediaPickerController
    {
        return $this->media ??= new MediaPickerController;
    }

    private function metadata(): PageMetadataController
    {
        return $this->metadata ??= new PageMetadataController;
    }

    private function impact(): SharedSectionImpactController
    {
        return $this->impact ??= new SharedSectionImpactController;
    }

    private function conflicts(): ConflictResolutionController
    {
        return $this->conflicts ??= new ConflictResolutionController($this->impact());
    }

    private function inspector(): InspectorSelectionController
    {
        return $this->inspector ??= new InspectorSelectionController($this->impact());
    }

    private function saver(): DraftSaveCoordinator
    {
        return $this->saver ??= new DraftSaveCoordinator;
    }

    /** @param callable(SiteScope, Viewer): void $work */
    private function withAllowed(string $action, callable $work): void
    {
        $this->withSite(function (SiteScope $s, Viewer $v) use ($action, $work): void {
            $this->authorizer()->assertAllowed($s, $v, $action, $this->nodeId);
            $work($s, $v);
        });
    }

    private function binding(SiteScope $scope, SiteUser $user): string
    {
        return hash('sha256', json_encode([$scope->installationId, $scope->siteId, $scope->accountId, $scope->physical->restoreEpoch, $user->principalId(), $this->nodeId, $this->locale], JSON_THROW_ON_ERROR));
    }

    private function originalDraft(SiteScope $scope): DraftDocument
    {
        if (! $this->form instanceof FormState) {
            throw new ContentException('not_mounted', 422, 'EditPage must be mounted before loading original draft.');
        }

        return DraftDocument::fromEnvelopeArray($scope, $this->form->kind, json_decode(Crypt::decryptString($this->draftBase), true, flags: JSON_THROW_ON_ERROR), $this->form->expectedVersion, $this->form->baseRevision);
    }

    private function loadServerDraft(SiteScope $scope): DraftDocument
    {
        if ($this->resumeRevision !== null) {
            return $this->rows()->read($scope, new RevisionKey(new DocumentKey($scope, $this->nodeId, $this->locale), $this->resumeRevision))->toDraftDocument();
        }

        return $this->rows()->readDraft($scope, new DocumentKey($scope, $this->nodeId, $this->locale))
            ?? throw new ContentException('hidden', 404, "Draft '{$this->nodeId}' not found.");
    }

    /** @param callable(SiteScope, Viewer): void $work */
    private function withSite(callable $work): void
    {
        $resolvedSiteId = null;
        request()->attributes->set('content.resolved_site', null);
        try {
            if (app()->bound(SiteScope::class) && app()->bound(Viewer::class)) {
                $scope = app(SiteScope::class);
                request()->attributes->set('content.resolved_site', $scope->siteId);
                $work($scope, app(Viewer::class));

                return;
            }
            $scope = app(ResolveSite::class)->handle(SiteInput::http(request()));
            $resolvedSiteId = $scope->siteId;
            request()->attributes->set('content.resolved_site', $resolvedSiteId);
            $principal = SiteUser::fromGuard();
            if (! $principal instanceof SiteUser) {
                throw new ContentException('authentication_required', 401, 'Authentication required.', meta: ['site' => $resolvedSiteId]);
            }
            $viewer = Viewer::authenticated($scope);
            app(SiteExecution::class)->run($scope, $viewer, static fn () => $work($scope, $viewer));
        } catch (Denied $e) {
            $rawStatus = $e->getCode();
            $status = $rawStatus !== 0 ? $rawStatus : 403;
            $code = match ($status) {
                401 => 'authentication_required', 404 => 'hidden', 409 => 'conflict', 422 => 'invalid_input', 503 => 'service_unavailable', default => 'forbidden'
            };
            $msg = $e->getMessage();
            throw new ContentException($code, $status, $msg !== '' ? $msg : $code, meta: ['site' => $resolvedSiteId], previous: $e);
        }
    }
}
