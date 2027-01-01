<?php

declare(strict_types=1);

namespace Flex\Content\Editing;

use Flex\Content\CreateMenu;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Filament\EditPage;
use Flex\Content\Internal\DocumentRows;
use Flex\Content\PageWorkspace;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;

/**
 * Coordinates page metadata (title/slug/SEO/parent), home selection, and menu item editing for EditPage.
 */
final readonly class PageMetadataController
{
    public const array SEO_SLOTS = ['title' => 'metaTitle', 'description' => 'metaDescription'];

    public function __construct(
        private CreateMenu $createMenu,
        private PageWorkspace $workspace,
    ) {}

    /** @return ?array<string, mixed> */
    public function setPageMetadata(EditPage $page, string $field, mixed $value): ?array
    {
        if (! $page->form instanceof FormState || $page->form->kind !== NodeKind::Page || ! in_array($field, ['slug', 'title', 'description', 'index', 'parentId'], true)) {
            throw new ContentException('invalid_input', 422, 'Unknown page metadata.');
        }
        if ($page->status === 'submitting' || $page->status === 'unknown') {
            $page->hasUnsavedChanges = true;

            return ['kind' => 'set_page_metadata', 'fieldId' => $field, 'value' => $value];
        }
        $this->applyPageMetadataToForm($page, $field, $value);
        self::clearFieldError($page, $field);
        $page->hasUnsavedChanges = true;
        $page->status = 'changed';

        return null;
    }

    public static function applySlotEdit(EditPage $page, string $slot, string $field, mixed $value): void
    {
        $page->dirtySlotValues[$slot][$field] = $value;
        if ($slot !== 'seo' || $page->form?->kind !== NodeKind::Page) {
            return;
        }
        $alias = array_search($field, self::SEO_SLOTS, true);
        if ($alias === false) {
            return;
        }

        // A missing form key leaves the host value untouched. Only the slot owns this edit now.
        $state = $page->form->toLivewire();
        unset($state['seo'][$alias]);
        $page->form = FormState::fromLivewire($state);
        self::clearFieldError($page, $alias);
    }

    private static function clearFieldError(EditPage $page, string $field): void
    {
        if ($page->fieldErrors === null) {
            return;
        }

        $path = isset(self::SEO_SLOTS[$field]) ? 'seo.'.$field : $field;
        $remaining = array_filter($page->fieldErrors, static fn (array $error): bool => ($error['field'] ?? null) !== $path);
        $page->fieldErrors = $remaining === [] ? null : array_values($remaining);
    }

    public function applyPageMetadataToForm(EditPage $page, string $field, mixed $value): void
    {
        if (! $page->form instanceof FormState) {
            throw new ContentException('not_mounted', 422, 'EditPage must be mounted first.');
        }
        $state = $page->form->toLivewire();
        if ($field === 'parentId') {
            if ($value !== null && ! is_string($value)) {
                throw new ContentException('invalid_parent_id', 422, 'Parent must be a page ID.');
            }
            $state['parentId'] = $value === '' ? null : $value;
        } elseif ($field === 'slug') {
            if (! is_string($value)) {
                throw new ContentException('invalid_slug', 422, 'Slug must be a string.');
            }
            $state['slug'] = $value;
        } else {
            /** @var array<string, mixed> $seo */
            $seo = is_array($state['seo'] ?? null) ? $state['seo'] : [];
            $seo[$field] = $value;
            $state['seo'] = $seo;
        }
        $page->form = FormState::fromLivewire($state);
    }

    public function openMenu(ExecutionContext $scope, Principal $viewer, string $locale): string
    {
        $id = 'main-menu';
        try {
            $id = $this->createMenu->handle($scope, $viewer, $locale);
        } catch (ContentException $e) {
            if ($e->errorCode !== 'revision_exists') {
                throw $e;
            }
        }

        return '/admin/pages/'.rawurlencode($id).'/edit?locale='.rawurlencode($locale);
    }

    public function selectMenuRevision(
        EditPage $page,
        ExecutionContext $scope,
        Principal $viewer,
        DocumentRows $rows,
        PageDraftMapper $mapper,
        int $revision,
    ): void {
        $key = new DocumentKey($scope, $page->nodeId, $page->locale);
        if (($rows->findNode($scope, $page->nodeId)['kind'] ?? null) !== NodeKind::Menu) {
            throw new ContentException('hidden', 404, 'Menu not found.');
        }
        if ($rows->readDraft($scope, $key) instanceof DraftDocument) {
            throw new ContentException('stale_draft', 409, 'An active draft already exists.');
        }
        $initial = $rows->read($scope, new RevisionKey($key, $revision))->toDraftDocument();
        $page->resumeRevision = $revision;
        $page->form = $mapper->toForm($scope, $viewer, $initial);
        $page->status = 'changed';
        $page->hasUnsavedChanges = true;
    }

    /** @return list<int> */
    public function menuRevisions(ExecutionContext $scope, DocumentRows $rows, string $nodeId, string $locale): array
    {
        if (($rows->findNode($scope, $nodeId)['kind'] ?? null) === NodeKind::Menu) {
            $latest = $rows->latestRevisionNumber($scope, new DocumentKey($scope, $nodeId, $locale));

            return $latest > 0 ? range($latest, 1) : [];
        }

        return [];
    }

    public function setMenuItem(EditPage $page, int $index, string $field, string $value): void
    {
        if ($page->form?->kind !== NodeKind::Menu || ! in_array($field, ['label', 'nodeId', 'href'], true)
            || ! isset($page->form->menuItems[$index])) {
            throw new ContentException('invalid_menu_item', 422, 'Unknown menu item or field.');
        }
        $items = $page->form->menuItems;
        if ($field === 'nodeId' || $field === 'href') {
            unset($items[$index]['nodeId'], $items[$index]['href']);
        }
        $items[$index][$field] = $value;
        $page->form = $page->form->withMenuItems($items);
        $page->hasUnsavedChanges = true;
        $page->status = 'changed';
    }

    public function addMenuItem(EditPage $page): void
    {
        if ($page->form?->kind !== NodeKind::Menu) {
            throw new ContentException('invalid_menu_body', 422, 'A menu is required.');
        }
        $page->form = $page->form->withMenuItems([...$page->form->menuItems, ['label' => '', 'nodeId' => '']]);
        $page->hasUnsavedChanges = true;
        $page->status = 'changed';
    }

    public function moveMenuItem(EditPage $page, int $index, int $direction): void
    {
        if ($page->form?->kind !== NodeKind::Menu || ! in_array($direction, [-1, 1], true)) {
            throw new ContentException('invalid_menu_order', 422, 'Invalid menu order.');
        }
        $items = $page->form->menuItems;
        $next = $index + $direction;
        if (isset($items[$index], $items[$next])) {
            [$items[$index], $items[$next]] = [$items[$next], $items[$index]];
            $page->form = $page->form->withMenuItems($items);
            $page->hasUnsavedChanges = true;
            $page->status = 'changed';
        }
    }

    public function removeMenuItem(EditPage $page, int $index): void
    {
        if ($page->form?->kind !== NodeKind::Menu || ! isset($page->form->menuItems[$index])) {
            throw new ContentException('invalid_menu_item', 422, 'Unknown menu item.');
        }
        $items = $page->form->menuItems;
        array_splice($items, $index, 1);
        $page->form = $page->form->withMenuItems($items);
        $page->hasUnsavedChanges = true;
        $page->status = 'changed';
    }

    /** @return list<array{nodeId: string, title: string}> */
    public function navigationTargets(ExecutionContext $scope, Principal $viewer, string $locale): array
    {
        return $this->workspace->navigationTargets($scope, $viewer, $locale);
    }
}
