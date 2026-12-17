<?php

declare(strict_types=1);

namespace FlexCMS\Content\Filament;

use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\SectionBody;
use CoreX\Context\Contracts\WorkScopeRunner;
use FlexCMS\Content\Editing\BlockPalette;
use FlexCMS\Content\Editing\SharedSections;
use FlexCMS\Content\Editing\FieldSchemaValidator;
use FlexCMS\Content\Documents\PageBody;
use Illuminate\Support\Facades\DB;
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
    use \Livewire\WithFileUploads;

    #[Locked]
    public ?array $imageTarget = null;
    public $mediaFile = null;
    public string $imageAlt = '';
    public bool $imageDecorative = false;
    #[Locked]
    public ?string $reviewedImage = null;
    #[Locked]
    public ?string $imageAfter = null;
    #[Locked]
    public ?string $uploadedImage = null;

    public function openImagePicker(string $instance, string $fieldId): void
    {
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use ($instance, $fieldId): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId);
            $field = $this->imageField($instance, $fieldId);
            $this->imageTarget = [$instance, $fieldId];
            $this->imageAlt = $field['value']['alt'] ?? '';
            $this->imageDecorative = $field['value']['decorative'] ?? false;
            $this->reviewedImage = null;
            $this->imageAfter = null;
            $this->uploadedImage = null;
        });
    }

    public function imageSources(): array
    {
        return $this->imageSourcePage()['items'];
    }

    public function imageSourcePage(): array
    {
        $sources = [];
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use (&$sources): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId);
            $sources = app(\FlexCMS\MediaPublication\SourceLibrary::class)->page($scope, $viewer, $this->imageAfter);
        });
        return $sources;
    }

    public function nextImages(): void
    {
        $this->imageAfter = $this->imageSourcePage()['next'] ?? $this->imageAfter;
    }

    public function firstImages(): void
    {
        $this->withSite(function (SiteScope $scope, Viewer $viewer): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId);
            $this->imageAfter = null;
        });
    }

    public function canManageImages(): bool
    {
        $allowed = false;
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use (&$allowed): void {
            $allowed = $this->authorizer()->can($scope, $viewer, 'publish', $this->nodeId);
        });
        return $allowed;
    }

    /** Publication panel calls this after sealing, then passes receipts to its ChangeSet. */
    public function prepareImages(int $revision): array
    {
        $grants = [];
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use ($revision, &$grants): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'publish', $this->nodeId);
            $grants = app(\FlexCMS\Content\Editing\PrepareImages::class)->handle($scope, $viewer,
                new \FlexCMS\Content\Documents\RevisionKey(new DocumentKey($scope, $this->nodeId, $this->locale), $revision));
        });
        return $grants;
    }

    public function chooseImage(string $fileId): void
    {
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use ($fileId): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId);
            [$instance, $fieldId] = $this->imageTarget ?? throw new ContentException('image_target', 422, 'Open an image field.');
            $this->imageField($instance, $fieldId);
            $source = app(\FlexCMS\MediaPublication\SourceLibrary::class)->source($scope, $viewer, $fileId);
            $image = new \FlexCMS\Content\Documents\ImageUse($source->fileId, $this->imageDecorative ? '' : $this->imageAlt, $this->imageDecorative);
            $this->setLocalField($instance, $fieldId, $image->toArray());
            $this->imageTarget = null;
        });
    }

    public function uploadImage(): void
    {
        $this->withSite(function (SiteScope $scope, Viewer $viewer): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId);
            [$instance, $fieldId] = $this->imageTarget ?? throw new ContentException('image_target', 422, 'Open an image field.');
            $this->imageField($instance, $fieldId);
            $file = $this->mediaFile;
            if (!$file instanceof \Illuminate\Http\UploadedFile || !$file->isValid() || $file->getSize() > 5242880) {
                throw new ContentException('upload', 422, 'Choose a JPEG or PNG up to 5 MiB.');
            }
            $source = app(\FlexCMS\MediaPublication\StoreSource::class)->handle($scope, $viewer, new \FlexCMS\MediaPublication\SourceUpload(
                'panel-'.hash('sha256', $file->get()), 'attachment', $file->getClientOriginalName(), $file->get()));
            $this->uploadedImage = $source->fileId;
            $this->mediaFile = null;
        });
    }

    public function reviewImageUses(string $fileId): void
    {
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use ($fileId): void {
            app(\FlexCMS\MediaPublication\SourceLibrary::class)->uses($scope, $viewer, $fileId);
            $this->reviewedImage = $fileId;
        });
    }

    public function reviewedImageUses(): array
    {
        if ($this->reviewedImage === null) { return []; }
        $uses = [];
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use (&$uses): void {
            $uses = app(\FlexCMS\MediaPublication\SourceLibrary::class)->uses($scope, $viewer, $this->reviewedImage);
        });
        return $uses;
    }

    public function revokeImageUse(string $grantId, bool $sourceWide = false): void
    {
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use ($grantId, $sourceWide): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'publish', $this->nodeId);
            $uses = $this->reviewedImageUses();
            foreach ($uses as $use) {
                if ($use['grant']['id'] !== $grantId) { continue; }
                app(\FlexCMS\MediaPublication\RevokeGrant::class)->handle($scope, $viewer,
                    new \FlexCMS\MediaPublication\GrantRef($grantId, $use['grant']['version']),
                    'panel-revoke-'.hash('sha256', ($sourceWide ? 'source:'.$this->reviewedImage : 'use:'.$grantId)), $sourceWide);
                return;
            }
            throw new ContentException('image_use', 404, 'Review current uses before revoking.');
        });
    }

    private function imageField(string $instance, string $fieldId): array
    {
        $find = function (array $slots) use (&$find, $instance, $fieldId): ?array {
            foreach ($slots as $items) {
                foreach ($items as $item) {
                    if (($item['instance'] ?? '') === $instance && ($item['action'] ?? '') !== 'delete') {
                        return $item['fields'][$fieldId] ?? null;
                    }
                    if ($field = $find($item['slots'] ?? [])) { return $field; }
                }
            }
            return null;
        };
        $field = $find($this->form?->slots ?? []);
        if (($field['spec']['type'] ?? '') !== 'image-use' || ($field['origin']['locked'] ?? false)) {
            throw new ContentException('image_target', 422, 'Choose an editable image field.');
        }
        return $field;
    }

    #[Locked]
    public string $nodeId = '';

    #[Locked]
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
    #[Locked]
    public array $sharedSections = [];
    /** @var array<string, array<string, mixed>> */
    #[Locked]
    public array $lockedValuesByInstance = [];
    /** @var array<string, array<string, mixed>> */
    #[Locked]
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
            $draft = $this->loadServerDraft($scope);
            $this->sharedSections = array_replace($this->sharedSections, app(SharedSections::class)->all($scope, $viewer, $this->locale));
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
        $this->withSite(fn (SiteScope $scope, Viewer $viewer) => $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId));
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
        $this->withSite(fn (SiteScope $scope, Viewer $viewer) => $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId));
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

    /** @return array<string, array<string, mixed>> */
    public function blockPalette(string $slotName): array
    {
        $palette = [];
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use ($slotName, &$palette): void {
            if (!$this->authorizer()->can($scope, $viewer, 'write', $this->nodeId)) { return; }
            if ($this->form?->kind === NodeKind::Page && isset($this->form->slots[$slotName])) {
                $palette = app(BlockPalette::class)->forSlot($slotName);
            }
        });
        return $palette;
    }

    /** @return array<string, array<string, mixed>> */
    public function availableSections(): array
    {
        $sections = [];
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use (&$sections): void {
            if (!$this->authorizer()->can($scope, $viewer, 'write', $this->nodeId)) { return; }
            $sections = app(SharedSections::class)->all($scope, $viewer, $this->locale);
        });
        return $sections;
    }

    public function addBlock(string $slotName, string $type, ?string $sectionId = null): void
    {
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use ($slotName, $type, $sectionId): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId);
            $this->assertStructuralEdit();
            $base = $this->loadServerDraft($scope);
            if (!$base->body instanceof PageBody || !isset($base->body->slots[$slotName])) {
                throw new ContentException('unknown_slot', 422, 'Slot is not declared on this page.');
            }
            $palette = app(BlockPalette::class);
            $schema = $palette->schema($type, $slotName);
            $shared = [];
            if ($sectionId !== null) {
                $sections = app(SharedSections::class)->require($scope, $viewer, $this->locale, $sectionId);
                $shared = $sections[$sectionId]['values'];
                if (!$palette->compatible($schema, $shared)) {
                    throw new ContentException('incompatible_section', 422, 'Section is incompatible with this block.');
                }
            }
            $slots = $this->form->slots;
            $instance = 'pending-'.bin2hex(random_bytes(8));
            $slots[$slotName][] = ['action' => 'add', 'instance' => $instance, 'type' => $type,
                'variant' => null, 'preset' => $sectionId, 'fields' => $palette->fields($schema, $shared), 'slots' => []];
            $this->form = $this->form->withSlots($slots);
            $this->focusInstance = $instance;
            $this->focusControl = 'block:'.$instance;
            $this->status = 'changed';
            $this->hasUnsavedChanges = true;
        });
    }

    public function setLinkField(string $instance, string $fieldId, string $part, string $value): void
    {
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use ($instance, $fieldId, $part, $value): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId);
            foreach ($this->form?->slots ?? [] as $items) {
                foreach ($items as $item) {
                    if ($item['instance'] === $instance) {
                        $schema = app(\FlexCMS\Render\Data\BlockRegistry::class)->require($item['type']);
                        if (($schema->fields[$fieldId]['type'] ?? '') !== 'link' || !in_array($part, ['label', 'href', 'nodeId'], true)) {
                            throw new ContentException('unknown_field', 422, 'Unknown link field.');
                        }
                        $link = is_array($item['fields'][$fieldId]['value']) ? $item['fields'][$fieldId]['value'] : [];
                        if ($part === 'href') { unset($link['nodeId'], $link['targetNodeId']); }
                        if ($part === 'nodeId') { unset($link['href'], $link['targetNodeId']); }
                        $link[$part] = $value;
                        $this->setLocalField($instance, $fieldId, $link);
                        return;
                    }
                }
            }
            throw new ContentException('unknown_instance', 422, 'Placement not found.');
        });
    }

    public function detachBlock(string $slotName, string $instance): void
    {
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use ($slotName, $instance): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId);
            $this->assertStructuralEdit();
            $slots = $this->form->slots;
            foreach ($slots[$slotName] ?? [] as $index => $item) {
                if ($item['instance'] === $instance && $item['preset'] !== null) {
                    $slots[$slotName][$index]['action'] = 'detach';
                    $slots[$slotName][$index]['expectedSectionVersion'] = $item['sectionVersion'] ?? null;
                    $this->form = $this->form->withSlots($slots);
                    $this->status = 'changed';
                    $this->hasUnsavedChanges = true;
                    return;
                }
            }
            throw new ContentException('not_linked_section', 422, 'Select a saved shared placement.');
        });
    }

    /** Saves a separate section document from a saved block; SaveDraft remains the document writer. */
    public function createSharedSection(string $slotName, string $instance): void
    {
        $this->withSite(function (SiteScope $scope, Viewer $viewer) use ($slotName, $instance): void {
            $this->authorizer()->assertAllowed($scope, $viewer, 'section_write', $this->nodeId);
            $this->assertStructuralEdit();
            if ($this->hasUnsavedChanges) {
                throw new ContentException('unsaved_changes', 422, 'Save the page before creating a section.');
            }
            DB::transaction(fn () => app(WorkScopeRunner::class)->run(app('sites.data'), function () use ($scope, $viewer, $slotName, $instance): void {
                $this->authorizer()->assertAllowed($scope, $viewer, 'section_write', $this->nodeId);
                $draft = $this->loadServerDraft($scope);
                $sections = app(SharedSections::class)->all($scope, $viewer, $this->locale);
                $serverForm = $this->mapper()->toForm($scope, $viewer, $draft, sharedSectionsOverride: $sections);
                foreach ($serverForm->slots[$slotName] ?? [] as $item) {
                    if ($item['instance'] !== $instance) {
                        continue;
                    }
                    $values = [];
                    $schema = app(BlockPalette::class)->schema($item['type'], $slotName);
                    foreach ($item['fields'] as $field => $data) {
                        $spec = $schema['fields'][$field];
                        if (in_array('shared', $spec['allowedLayers'] ?? ['shared'], true) && FieldSchemaValidator::accepts($spec, $data['value'])) {
                            $values[$field] = $data['value'];
                        }
                    }
                    if ($values === []) {
                        throw new ContentException('incompatible_section', 422, 'Block has no shareable fields.');
                    }
                    $id = 'section-'.bin2hex(random_bytes(16));
                    $this->rows()->createNode($scope, $id, NodeKind::Section);
                    $initial = new DraftDocument(1, 1, NodeKind::Section, new DocumentKey($scope, $id, $this->locale), 0, null, new SectionBody($values));
                    $this->saveDraft()->handle($scope, $viewer,
                        new DraftPatch($id, $this->locale, 0, $serverForm->schemaRef, 'create-'.$id, []), $initial);
                    $this->announcements[] = 'Создана общая секция '.$id;
                    return;
                }
                throw new ContentException('unknown_instance', 422, 'Saved placement not found.');
            }));
        });
    }

    private function assertStructuralEdit(): void
    {
        if ($this->form === null || in_array($this->status, ['submitting', 'unknown'], true)) {
            throw new ContentException('save_in_progress', 409, 'Wait for the current save.');
        }
    }

    public function copyBlock(string $slotName, string $instance): void
    {
        $this->withSite(fn (SiteScope $scope, Viewer $viewer) => $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId));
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

        if (in_array($items[$idx]['action'] ?? 'keep', ['add', 'copy'], true)) {
            throw new ContentException('unsaved_source', 422, 'Сохраните блок перед копированием.');
        }
        $this->withSite(function (SiteScope $scope) use ($instance): void {
            $draft = $this->loadServerDraft($scope);
            $find = function (array $slots) use (&$find, $instance): bool {
                foreach ($slots as $slot) {
                    foreach ($slot->placements as $placement) {
                        if ($placement->instance === $instance || $find($placement->slots)) { return true; }
                    }
                }
                return false;
            };
            if (!$draft->body instanceof PageBody || !$find($draft->body->slots)) {
                throw new ContentException('unsaved_source', 422, 'Сохраните блок перед копированием.');
            }
        });

        array_splice($items, $idx + 1, 0, [[
            'action' => 'copy',
            'sourceInstance' => $instance,
            'instance' => 'pending-copy-'.bin2hex(random_bytes(8)),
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
        $this->withSite(fn (SiteScope $scope, Viewer $viewer) => $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId));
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
        $this->withSite(fn (SiteScope $scope, Viewer $viewer) => $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId));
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

        if (in_array($items[$idx]['action'] ?? 'keep', ['add', 'copy'], true)) {
            array_splice($items, $idx, 1);
        } else {
            $items[$idx]['action'] = 'delete';
        }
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
            if ($this->form === null || $this->form->kind !== NodeKind::Page || !in_array($field, ['slug', 'title', 'description', 'index'], true)) {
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
        if ($field === 'slug') {
            if (!is_string($value)) {
                throw new ContentException('invalid_slug', 422, 'Slug must be a string.');
            }
            $state['slug'] = $value;
        } else {
            $state['seo'][$field] = $value;
        }
        $this->form = FormState::fromLivewire($state);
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
            $this->authorizer()->assertAllowed($scope, $viewer, 'write', $this->nodeId);
            $this->sharedSections = array_replace($this->sharedSections, app(SharedSections::class)->all($scope, $viewer, $this->locale));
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
                $receipt = $this->saveDraft()->handle(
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
        $resolvedSiteId = null;
        request()->attributes->set('content.resolved_site', null);
        try {
            if (app()->bound(SiteScope::class) && app()->bound(Viewer::class)) {
                $scope = app(SiteScope::class);
                $resolvedSiteId = $scope->siteId;
                request()->attributes->set('content.resolved_site', $resolvedSiteId);
                $work($scope, app(Viewer::class));
                return;
            }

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
                503 => 'service_unavailable',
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
        $edit = function (array &$current) use (&$edit, &$found, $instance, $fieldId, $value, $mode): void {
            foreach ($current as &$items) {
                foreach ($items as &$item) {
                    if (($item['instance'] ?? null) === $instance) {
                        $item['fields'][$fieldId] = array_replace($item['fields'][$fieldId] ?? [], [
                            'mode' => $mode, 'value' => in_array($mode, ['explicit_null', 'reset'], true) ? null : $value,
                            'dirty' => true, 'origin' => $item['fields'][$fieldId]['origin'] ?? [],
                        ]);
                        $found = true;
                        return;
                    }
                    if (isset($item['slots'])) {
                        $edit($item['slots']);
                        if ($found) { return; }
                    }
                }
            }
        };
        $edit($slots);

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
        $find = function (array $slots) use (&$find, $instance, $fieldId): ?array {
            foreach ($slots as $items) {
                foreach ($items as $item) {
                    if (($item['instance'] ?? null) === $instance) {
                        return $item['fields'][$fieldId]['spec'] ?? null;
                    }
                    $spec = $find($item['slots'] ?? []);
                    if ($spec !== null) { return $spec; }
                }
            }
            return null;
        };
        $spec = $find($this->form->slots);
        if (($spec['type'] ?? '') === 'integer' && preg_match('/^-?[0-9]+$/', $value) === 1) {
            return (int) $value;
        }
        if (in_array($spec['type'] ?? '', ['link', 'image-use', 'list'], true)) {
            try {
                return json_decode($value, true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new ContentException('invalid_field', 422, 'Invalid structured field.');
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
