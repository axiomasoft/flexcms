<?php

declare(strict_types=1);

namespace FlexCMS\Content\Filament;

use AzGuard\Filament\Concerns\AuthorizesPage;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use FlexCMS\Content\CreateMenu;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Panels\Registries\NavigationRegistry;

final class MenusPage extends Page implements HasTable
{
    use AuthorizesPage;
    use InteractsWithTable;

    protected static ?string $slug = 'menus';

    protected static ?string $azguardKey = 'menus';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBars3;

    protected static ?int $navigationSort = 12;

    protected string $view = 'content::filament.menus-page';

    public static function getNavigationGroup(): string
    {
        return NavigationRegistry::GROUP_CONTENT;
    }

    public static function getNavigationLabel(): string
    {
        return 'Menus';
    }

    public function getTitle(): string
    {
        return 'Menus';
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('create_menu')
                ->label('Create menu')
                ->icon(Heroicon::OutlinedPlus)
                ->schema([
                    Select::make('menu_id')
                        ->label('Menu location')
                        ->options([
                            'main-menu' => 'Main menu',
                            'header' => 'Header',
                            'footer' => 'Footer',
                            'sidebar' => 'Sidebar',
                        ])
                        ->default('header')
                        ->required(),
                    TextInput::make('locale')
                        ->label('Locale')
                        ->default(fn (): string => app()->bound(ExecutionContext::class) ? app(ExecutionContext::class)->locale : 'ru')
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $menuId = is_string($data['menu_id'] ?? null) ? $data['menu_id'] : 'main-menu';
                    $locale = is_string($data['locale'] ?? null) ? $data['locale'] : 'ru';
                    app(CreateMenu::class)->handle(app(ExecutionContext::class), app(Principal::class), $locale, $menuId);
                    Notification::make()->success()->title("Menu '{$menuId}' ready")->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => [
                'main-menu' => ['menuId' => 'main-menu', 'label' => 'Main menu'],
                'header' => ['menuId' => 'header', 'label' => 'Header'],
                'footer' => ['menuId' => 'footer', 'label' => 'Footer'],
                'sidebar' => ['menuId' => 'sidebar', 'label' => 'Sidebar'],
            ])
            ->columns([
                TextColumn::make('menuId')->label('Menu ID')->badge(),
                TextColumn::make('label')->label('Location'),
            ])
            ->recordActions([
                Action::make('edit')
                    ->label('Edit')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->url(static fn (array $record): string => PageEditorPage::getUrl(['nodeId' => is_string($record['menuId'] ?? null) ? $record['menuId'] : 'main-menu'])),
            ]);
    }
}
