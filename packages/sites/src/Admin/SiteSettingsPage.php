<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Admin;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use FlexCMS\Sites\Admin\Contracts\RequiresSiteRight;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SiteSettingsRepository;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;

final class SiteSettingsPage extends Page implements RequiresSiteRight
{
    use AuthorizesPage;

    protected static ?string $slug = 'site-settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 30;

    protected string $view = 'sites-admin::filament.site-settings-page';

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
        return 'Settings';
    }

    public function getTitle(): string
    {
        return 'Site Settings';
    }

    /** @return array<string, mixed> */
    public function currentSettings(): array
    {
        if (! app()->bound(SiteScope::class)) {
            return [];
        }

        return app(SiteSettingsRepository::class)->all(app(SiteScope::class));
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('save_settings')
                ->label('Edit settings')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->schema([
                    TextInput::make('site_name')->label('Site name')->default(fn (): string => (string) ($this->currentSettings()['siteName'] ?? '')),
                    TextInput::make('tagline')->label('Tagline')->default(fn (): string => (string) ($this->currentSettings()['tagline'] ?? '')),
                    Textarea::make('default_description')->label('Default meta description')->default(fn (): string => (string) ($this->currentSettings()['defaultMetaDescription'] ?? '')),
                    TextInput::make('default_theme')->label('Default theme')->default(fn (): string => (string) ($this->currentSettings()['defaultTheme'] ?? 'agency')),
                    TextInput::make('footer_text')->label('Footer text')->default(fn (): string => (string) ($this->currentSettings()['footerText'] ?? '')),
                ])
                ->action(function (array $data): void {
                    $scope = app(SiteScope::class);
                    app(SiteSettingsRepository::class)->setMany($scope, [
                        'siteName' => is_string($data['site_name'] ?? null) ? $data['site_name'] : '',
                        'tagline' => is_string($data['tagline'] ?? null) ? $data['tagline'] : '',
                        'defaultMetaDescription' => is_string($data['default_description'] ?? null) ? $data['default_description'] : '',
                        'defaultTheme' => is_string($data['default_theme'] ?? null) ? $data['default_theme'] : 'agency',
                        'footerText' => is_string($data['footer_text'] ?? null) ? $data['footer_text'] : '',
                    ]);
                    Notification::make()->success()->title('Site settings saved')->send();
                }),
        ];
    }
}
