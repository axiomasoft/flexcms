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
use Packman\Filament\Concerns\Authorization\AuthorizesPage;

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

    public static function getNavigationGroup(): string
    {
        return self::trans('admin.nav.access');
    }

    public static function getNavigationLabel(): string
    {
        return self::trans('admin.editors.navigation');
    }

    public function getTitle(): string
    {
        return self::trans('admin.editors.plural_label');
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('invite')
                ->label(self::trans('admin.editors.actions.invite'))
                ->icon(Heroicon::OutlinedPlus)
                ->modalHeading(self::trans('admin.editors.actions.invite'))
                ->schema([
                    TextInput::make('login_key')
                        ->label(self::trans('admin.editors.columns.email'))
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
                    $loginKey = $data['login_key'] ?? '';
                    $password = $data['password'] ?? '';
                    app(Editors::class)->add(static fn (): array => [
                        'login_key' => is_string($loginKey) ? $loginKey : '',
                        'password' => is_string($password) ? $password : '',
                    ]);

                    Notification::make()
                        ->success()
                        ->title(self::trans('admin.editors.messages.invited'))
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
                    ->label(self::trans('admin.editors.columns.email'))
                    ->searchable(),
                TextColumn::make('subject_id')
                    ->label(self::trans('admin.common.labels.id'))
                    ->copyable(),
                TextColumn::make('role')
                    ->label(self::trans('admin.editors.columns.role'))
                    ->badge()
                    ->color('primary'),
            ])
            ->recordActions([
                Action::make('revoke')
                    ->label(self::trans('admin.editors.actions.revoke'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (array $record): void {
                        $subjectId = $record['subject_id'] ?? '';
                        app(Editors::class)->revoke(is_string($subjectId) ? $subjectId : '');

                        Notification::make()
                            ->success()
                            ->title(self::trans('admin.editors.messages.suspended'))
                            ->send();
                    }),
            ])
            ->emptyStateHeading(self::trans('admin.editors.plural_label'));
    }

    /** @return array<string, array<string, string>> */
    private function loadRecords(): array
    {
        $rows = [];
        foreach (app(Editors::class)->index() as $member) {
            $id = is_string($member->subject_id ?? null) ? $member->subject_id : '';
            $loginKey = is_string($member->login_key ?? null) ? $member->login_key : '';
            $rows[$id] = [
                'subject_id' => $id,
                'login_key' => $loginKey,
                'role' => self::trans('admin.editors.label'),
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
