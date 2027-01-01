<?php

declare(strict_types=1);

namespace Flex\Content\Filament\Resources\Pages;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Flex\Content\Editing\EditorSlotCoordinator;
use Flex\Content\Filament\PageResource;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;

final class EditPageRecord extends EditRecord
{
    public const string SLOT_REGION = EditorSlotCoordinator::SLOT_REGION;

    public const string SLOT_FORM_TABS = EditorSlotCoordinator::SLOT_FORM_TABS;

    /** @var list<string> */
    public const array SLOT_REGIONS = EditorSlotCoordinator::SLOT_REGIONS;

    #[\Override]
    protected static string $resource = PageResource::class;

    #[\Override]
    protected string $view = 'content::filament.edit-page-record';

    #[Locked]
    public string $nodeId = '';

    #[Locked]
    public string $documentBinding = '';

    #[Locked]
    public string $locale = 'ru';

    #[Locked]
    public ?int $expectedLockVersion = null;

    public bool $lockConflictDetected = false;

    public function mount(int|string $record): void
    {
        // Keep the route key validated by binding. The record's other key can be ambiguous.
        $this->nodeId = (string) $record;
        parent::mount($record);

        $current = $this->getRecord();
        $this->documentBinding = self::documentBinding($current);
        $requestedLocale = request()->query('locale');
        if (is_string($requestedLocale) && $requestedLocale !== '') {
            $this->locale = $requestedLocale;
        } elseif (app()->bound(ExecutionContext::class)) {
            $this->locale = app(ExecutionContext::class)->locale;
        }

        $version = $current->getAttribute('lock_version');
        $this->expectedLockVersion = is_int($version) ? $version : 1;
    }

    #[\Override]
    protected function resolveRecordFromLivewire(Model $model): Model
    {
        // Touching the lazy model would first load a document by UUID alone, outside the resource scope.
        $record = $this->resolveRecord($this->nodeId);
        abort_unless(self::documentBinding($record) === $this->documentBinding, 404);

        return $record;
    }

    private static function documentBinding(Model $record): string
    {
        return hash('sha256', json_encode([
            $record->getAttribute('installation_id'),
            $record->getAttribute('site_id'),
            $record->getKey(),
        ], JSON_THROW_ON_ERROR));
    }

    public function editorNodeId(): string
    {
        return $this->nodeId;
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        $nodeId = $this->editorNodeId();

        return [
            Action::make('view_any')
                ->label(self::t('admin.common.actions.back'))
                ->icon(Heroicon::OutlinedDocumentText)
                ->color('gray')
                ->url(PageResource::getUrl('index')),
            Action::make('view')
                ->label(self::t('admin.pages.actions.preview'))
                ->icon(Heroicon::OutlinedEye)
                ->color('info')
                ->action(fn () => $this->dispatch('content-editor-preview', nodeId: $nodeId, locale: $this->locale)),
            Action::make('update')
                ->label(self::t('admin.common.actions.save'))
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('primary')
                ->action(fn () => $this->dispatch('content-editor-save', nodeId: $nodeId, locale: $this->locale)),
        ];
    }

    /** @return list<Action> */
    protected function getFormActions(): array
    {
        return [];
    }

    private static function t(string $key): string
    {
        $value = __($key);

        return is_string($value) ? $value : $key;
    }

    protected function beforeSave(): void
    {
        $expected = $this->expectedLockVersion;
        if ($expected === null) {
            return;
        }

        $freshVersion = $this->readCurrentLockVersion($this->getRecord());
        $this->assertLockVersion($expected, $freshVersion);
    }

    /**
     * Performs an atomic conditional `WHERE lock_version = ?` update incrementing `lock_version`
     * so concurrent tabs cannot overwrite each other between `beforeSave()` and `UPDATE`.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $expected = $this->expectedLockVersion;
        $docId = $record->getAttribute('document_id');
        if ($expected === null || ! is_string($docId) || $docId === '') {
            return parent::handleRecordUpdate($record, $data);
        }

        $nextVersion = $expected + 1;
        $updatePayload = $data;
        $updatePayload['lock_version'] = $nextVersion;
        unset($updatePayload['document_id'], $updatePayload['installation_id'], $updatePayload['site_id']);

        $query = DB::table($record->getTable())
            ->where('document_id', $docId)
            ->where('lock_version', $expected);

        $instId = $record->getAttribute('installation_id');
        $siteId = $record->getAttribute('site_id');
        if (is_string($instId) && $instId !== '') {
            $query->where('installation_id', $instId);
        }
        if (is_string($siteId) && $siteId !== '') {
            $query->where('site_id', $siteId);
        }

        $affected = $query->update($updatePayload);
        if ($affected === 0) {
            $fresh = $this->readCurrentLockVersion($record);
            $this->assertLockVersion($expected, $fresh ?? ($expected + 1));
        }

        $this->expectedLockVersion = $nextVersion;
        $record->fill($updatePayload);

        return $record;
    }

    /**
     * Checks optimistic lock version; halts with rollback and preserves entered form data on conflict.
     */
    private function assertLockVersion(int $expected, ?int $freshVersion): void
    {
        if ($freshVersion !== null && $freshVersion !== $expected) {
            $this->lockConflictDetected = true;
            $this->expectedLockVersion = $freshVersion;

            Notification::make()
                ->warning()
                ->title('Conflict detected')
                ->body('This document was modified in another tab. Your entered changes have been preserved.')
                ->send();

            $this->halt(true);
        }
    }

    /**
     * Exposed as a narrow testable seam around the optimistic lock check.
     */
    protected function readCurrentLockVersion(Model $record): ?int
    {
        $docId = $record->getAttribute('document_id');
        if (! is_string($docId) || $docId === '') {
            return null;
        }

        $query = DB::table($record->getTable())->where('document_id', $docId);
        $instId = $record->getAttribute('installation_id');
        $siteId = $record->getAttribute('site_id');
        if (is_string($instId) && $instId !== '') {
            $query->where('installation_id', $instId);
        }
        if (is_string($siteId) && $siteId !== '') {
            $query->where('site_id', $siteId);
        }

        $value = $query->value('lock_version');

        return is_numeric($value) ? (int) $value : null;
    }
}
