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
use Symfony\Component\HttpFoundation\StreamedResponse;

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

    public static function getNavigationGroup(): string
    {
        return self::trans('admin.nav.communication');
    }

    public static function getNavigationLabel(): string
    {
        return self::trans('admin.forms.navigation');
    }

    public function getTitle(): string
    {
        return self::trans('admin.forms.plural_label');
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('export_csv')
                ->label('Export CSV')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->action(function (): StreamedResponse {
                    $records = $this->loadRecords();

                    return response()->streamDownload(static function () use ($records): void {
                        $out = fopen('php://output', 'w');
                        if ($out === false) {
                            return;
                        }
                        fputcsv($out, ['receipt', 'reply', 'body'], escape: '\\');
                        foreach ($records as $row) {
                            fputcsv($out, [$row['receipt'], $row['reply'], $row['body']], escape: '\\');
                        }
                        fclose($out);
                    }, 'submissions.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->loadRecords())
            ->columns([
                TextColumn::make('receipt')
                    ->label(self::trans('admin.forms.columns.receipt'))
                    ->copyable()
                    ->searchable(),
                TextColumn::make('reply')
                    ->label(self::trans('admin.forms.columns.reply'))
                    ->searchable(),
                TextColumn::make('preview')
                    ->label(self::trans('admin.forms.fields.body'))
                    ->limit(80),
            ])
            ->recordActions([
                Action::make('view')
                    ->label(self::trans('admin.forms.actions.view'))
                    ->icon(Heroicon::OutlinedEye)
                    ->modalHeading(self::trans('admin.forms.label'))
                    ->modalContent(static function (array $record): Htmlable {
                        /** @var view-string $viewName */
                        $viewName = 'forms::filament.submission-modal';

                        return view($viewName, ['record' => $record]);
                    })
                    ->modalSubmitAction(false),
                Action::make('delete')
                    ->label(self::trans('admin.forms.actions.delete'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (array $record): void {
                        $receipt = $record['receipt'] ?? '';
                        app(Inbox::class)->delete(is_string($receipt) ? $receipt : '');

                        Notification::make()
                            ->success()
                            ->title(self::trans('admin.forms.messages.deleted'))
                            ->send();
                    }),
            ])
            ->emptyStateHeading(self::trans('admin.forms.messages.empty'));
    }

    /** @return array<string, array<string, string>> */
    private function loadRecords(): array
    {
        $rows = [];
        foreach (app(Inbox::class)->index() as $message) {
            $receipt = is_string($message->receipt ?? null) ? $message->receipt : '';
            $body = is_string($message->body ?? null) ? $message->body : '';
            $reply = is_string($message->reply ?? null) ? $message->reply : '—';
            $rows[$receipt] = [
                'receipt' => $receipt,
                'reply' => $reply,
                'body' => $body,
                'preview' => $body,
            ];
        }

        return $rows;
    }

    private static function trans(string $key): string
    {
        $value = __($key);

        return is_string($value) ? $value : $key;
    }
}
