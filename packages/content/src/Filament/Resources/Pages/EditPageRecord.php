<?php

declare(strict_types=1);

namespace FlexCMS\Content\Filament\Resources\Pages;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use FlexCMS\Content\Filament\PageResource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class EditPageRecord extends EditRecord
{
    protected static string $resource = PageResource::class;

    public ?int $expectedLockVersion = null;

    public bool $lockConflictDetected = false;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $current = $this->getRecord();
        $version = $current->getAttribute('lock_version');
        $this->expectedLockVersion = is_int($version) ? $version : 1;
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        $record = $this->getRecord();
        $docId = $record->getAttribute('document_id');
        if (! is_string($docId) || $docId === '') {
            return [];
        }

        return [
            Action::make('open_visual_editor')
                ->label('Visual Editor')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->url('/admin/content/editor/'.rawurlencode($docId)),
        ];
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
    public function assertLockVersion(int $expected, ?int $freshVersion): void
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
