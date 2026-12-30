<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Filament;

use AzGuard\Filament\Concerns\AuthorizesPage;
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
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Publication\Filament\Clusters\PublicationCluster;
use FlexCMS\Publication\Redirects\RedirectManager;

final class RedirectsPage extends Page implements HasTable
{
    use AuthorizesPage;
    use InteractsWithTable;

    protected static ?string $cluster = PublicationCluster::class;

    protected static ?string $slug = 'redirects-legacy';

    protected static ?string $azguardKey = 'publication.redirects-legacy';

    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?int $navigationSort = 15;

    protected string $view = 'publication-admin::filament.redirects-page';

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
                    TextInput::make('target_path')->label('Target path')->placeholder('/new-path'),
                    Select::make('status_code')->label('Status')->options([
                        301 => '301 Permanent',
                        302 => '302 Temporary',
                        307 => '307 Temporary',
                        308 => '308 Permanent',
                        410 => '410 Gone',
                    ])->default(301)->required(),
                    Toggle::make('active')->label('Active')->default(true),
                ])
                ->action(function (array $data): void {
                    if (! app()->bound(ExecutionContext::class)) {
                        return;
                    }
                    $scope = app(ExecutionContext::class);
                    app(RedirectManager::class)->save(
                        scope: $scope,
                        sourcePath: is_string($data['source_path'] ?? null) ? $data['source_path'] : '',
                        targetPath: is_string($data['target_path'] ?? null) ? $data['target_path'] : null,
                        statusCode: is_int($data['status_code'] ?? null) ? $data['status_code'] : (is_string($data['status_code'] ?? null) ? (int) $data['status_code'] : 301),
                        active: (bool) ($data['active'] ?? true),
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
                TextColumn::make('targetPath')->label('Target')->default('—'),
                TextColumn::make('statusCode')->label('Status')->badge(),
                IconColumn::make('active')->label('Active')->boolean(),
            ])
            ->recordActions([
                Action::make('delete')
                    ->label('Delete')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (array $record): void {
                        if (! app()->bound(ExecutionContext::class)) {
                            return;
                        }
                        $sourcePath = $record['sourcePath'] ?? '';
                        if (is_string($sourcePath) && $sourcePath !== '') {
                            app(RedirectManager::class)->remove(app(ExecutionContext::class), $sourcePath);
                            Notification::make()->success()->title('Redirect deleted')->send();
                        }
                    }),
            ])
            ->emptyStateHeading('No redirects configured');
    }

    /** @return array<string, array{id: string, locale: string, sourcePath: string, targetPath: string, statusCode: int, active: bool}> */
    private function loadRows(): array
    {
        if (! app()->bound(ExecutionContext::class)) {
            return [];
        }

        $rows = [];
        foreach (app(RedirectManager::class)->all(app(ExecutionContext::class)) as $item) {
            $rows[$item['locale'].':'.$item['sourcePath']] = $item;
        }

        return $rows;
    }
}
