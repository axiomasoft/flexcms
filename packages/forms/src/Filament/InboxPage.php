<?php

declare(strict_types=1);

namespace FlexCMS\Forms\Filament;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use FlexCMS\Forms\Inbox;
use FlexCMS\Sites\Admin\Contracts\RequiresSiteRight;
use Illuminate\Contracts\Support\Htmlable;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;
use UnitEnum;

final class InboxPage extends Page implements HasTable, RequiresSiteRight
{
    use AuthorizesPage;
    use InteractsWithTable;

    protected static ?string $slug = 'inbox';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInbox;

    protected static ?int $navigationSort = 10;

    protected string $view = 'forms::filament.inbox-page';

    public static function siteRight(): string
    {
        return 'inbox';
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('admin.nav.communication');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('admin.forms.navigation');
    }

    public function getTitle(): string|Htmlable
    {
        return __('admin.forms.plural_label');
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->loadRecords())
            ->columns([
                TextColumn::make('receipt')
                    ->label(__('admin.forms.columns.receipt'))
                    ->copyable()
                    ->searchable(),
                TextColumn::make('reply')
                    ->label(__('admin.forms.columns.reply'))
                    ->searchable(),
                TextColumn::make('preview')
                    ->label(__('admin.forms.fields.body'))
                    ->limit(80),
            ])
            ->recordActions([
                Action::make('view')
                    ->label(__('admin.forms.actions.view'))
                    ->icon(Heroicon::OutlinedEye)
                    ->modalHeading(__('admin.forms.label'))
                    ->modalContent(static fn (array $record): Htmlable => view('forms::filament.submission-modal', [
                        'record' => $record,
                    ]))
                    ->modalSubmitAction(false),
                Action::make('delete')
                    ->label(__('admin.forms.actions.delete'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (array $record): void {
                        app(Inbox::class)->delete((string) ($record['receipt'] ?? ''));

                        Notification::make()
                            ->success()
                            ->title(__('admin.forms.messages.deleted'))
                            ->send();
                    }),
            ])
            ->emptyStateHeading(__('admin.forms.messages.empty'));
    }

    /** @return array<string, array<string, mixed>> */
    private function loadRecords(): array
    {
        $rows = [];
        foreach (app(Inbox::class)->index() as $message) {
            $receipt = (string) $message->receipt;
            $body = (string) ($message->body ?? '');
            $rows[$receipt] = [
                'receipt' => $receipt,
                'reply' => (string) ($message->reply ?? '—'),
                'body' => $body,
                'preview' => $body,
            ];
        }

        return $rows;
    }
}
