<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Admin;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use FlexCMS\Sites\Admin\Contracts\RequiresSiteRight;
use FlexCMS\Sites\Editors;
use Illuminate\Contracts\Support\Htmlable;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;
use UnitEnum;

final class EditorsPage extends Page implements HasTable, RequiresSiteRight
{
    use AuthorizesPage;
    use InteractsWithTable;

    protected static ?string $slug = 'editors';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?int $navigationSort = 10;

    protected string $view = 'sites-admin::filament.editors-page';

    public static function siteRight(): string
    {
        return 'panel';
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('admin.nav.access');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('admin.editors.navigation');
    }

    public function getTitle(): string|Htmlable
    {
        return __('admin.editors.plural_label');
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('invite')
                ->label(__('admin.editors.actions.invite'))
                ->icon(Heroicon::OutlinedPlus)
                ->modalHeading(__('admin.editors.actions.invite'))
                ->schema([
                    TextInput::make('login_key')
                        ->label(__('admin.editors.columns.email'))
                        ->required()
                        ->maxLength(191),
                    TextInput::make('password')
                        ->label('Password')
                        ->password()
                        ->required()
                        ->minLength(12)
                        ->maxLength(72),
                ])
                ->action(function (array $data): void {
                    app(Editors::class)->add(static fn (): array => [
                        'login_key' => (string) ($data['login_key'] ?? ''),
                        'password' => (string) ($data['password'] ?? ''),
                    ]);

                    Notification::make()
                        ->success()
                        ->title(__('admin.editors.messages.invited'))
                        ->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->loadRecords())
            ->columns([
                TextColumn::make('login_key')
                    ->label(__('admin.editors.columns.email'))
                    ->searchable(),
                TextColumn::make('subject_id')
                    ->label(__('admin.common.labels.id'))
                    ->copyable(),
                TextColumn::make('role')
                    ->label(__('admin.editors.columns.role'))
                    ->badge()
                    ->color('primary'),
            ])
            ->recordActions([
                Action::make('revoke')
                    ->label(__('admin.editors.actions.revoke'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (array $record): void {
                        app(Editors::class)->revoke((string) ($record['subject_id'] ?? ''));

                        Notification::make()
                            ->success()
                            ->title(__('admin.editors.messages.suspended'))
                            ->send();
                    }),
            ])
            ->emptyStateHeading(__('admin.editors.plural_label'));
    }

    /** @return array<string, array<string, mixed>> */
    private function loadRecords(): array
    {
        $rows = [];
        foreach (app(Editors::class)->index() as $member) {
            $id = (string) $member->subject_id;
            $rows[$id] = [
                'subject_id' => $id,
                'login_key' => (string) $member->login_key,
                'role' => __('admin.editors.label'),
            ];
        }

        return $rows;
    }
}
