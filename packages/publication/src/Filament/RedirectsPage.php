<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Filament;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use FlexCMS\Publication\Redirects\RedirectManager;
use FlexCMS\Sites\Admin\Contracts\RequiresSiteRight;
use FlexCMS\Sites\SiteScope;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;

final class RedirectsPage extends Page implements HasTable, RequiresSiteRight
{
    use AuthorizesPage;
    use InteractsWithTable;

    protected static ?string $slug = 'redirects';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?int $navigationSort = 15;

    protected string $view = 'publication-admin::filament.redirects-page';

    public static function siteRight(): string
    {
        return 'publish';
    }

    public static function getNavigationGroup(): string
    {
        return 'Site';
    }

    public static function getNavigationLabel(): string
    {
        return 'Redirects';
    }

    public function getTitle(): string
    {
        return 'Redirects';
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('create_redirect')
                ->label('Add redirect')
                ->icon(Heroicon::OutlinedPlus)
                ->schema([
                    TextInput::make('source_path')->label('Source path')->placeholder('/old-path')->required(),
                    TextInput::make('target_url')->label('Target URL')->placeholder('/new-path'),
                    Select::make('status_code')->label('Status')->options([
                        301 => '301 Permanent',
                        302 => '302 Temporary',
                        410 => '410 Gone',
                    ])->default(301)->required(),
                    Toggle::make('active')->label('Active')->default(true),
                    TextInput::make('note')->label('Note'),
                ])
                ->action(function (array $data): void {
                    $scope = app(SiteScope::class);
                    app(RedirectManager::class)->save(
                        scope: $scope,
                        sourcePath: is_string($data['source_path'] ?? null) ? $data['source_path'] : '',
                        targetUrl: is_string($data['target_url'] ?? null) ? $data['target_url'] : null,
                        statusCode: is_int($data['status_code'] ?? null) ? $data['status_code'] : (is_string($data['status_code'] ?? null) ? (int) $data['status_code'] : 301),
                        active: (bool) ($data['active'] ?? true),
                        note: is_string($data['note'] ?? null) ? $data['note'] : null,
                    );
                    Notification::make()->success()->title('Redirect saved')->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->loadRows())
            ->columns([
                TextColumn::make('sourcePath')->label('Source')->copyable()->searchable(),
                TextColumn::make('targetUrl')->label('Target')->default('—'),
                TextColumn::make('statusCode')->label('Status')->badge(),
                IconColumn::make('active')->label('Active')->boolean(),
                TextColumn::make('note')->label('Note')->default('—'),
            ])
            ->recordActions([
                Action::make('delete')
                    ->label('Delete')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (array $record): void {
                        $sourcePath = $record['sourcePath'] ?? '';
                        if (is_string($sourcePath) && $sourcePath !== '') {
                            app(RedirectManager::class)->remove(app(SiteScope::class), $sourcePath);
                            Notification::make()->success()->title('Redirect deleted')->send();
                        }
                    }),
            ])
            ->emptyStateHeading('No redirects configured');
    }

    /** @return array<string, array{sourcePath: string, targetUrl: ?string, statusCode: int, active: bool, note: ?string}> */
    private function loadRows(): array
    {
        if (! app()->bound(SiteScope::class)) {
            return [];
        }

        $rows = [];
        foreach (app(RedirectManager::class)->all(app(SiteScope::class)) as $item) {
            $rows[$item['sourcePath']] = $item;
        }

        return $rows;
    }
}
