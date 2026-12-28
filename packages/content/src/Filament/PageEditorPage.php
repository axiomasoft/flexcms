<?php

declare(strict_types=1);

namespace FlexCMS\Content\Filament;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use FlexCMS\Sites\Admin\Contracts\RequiresSiteRight;
use FlexCMS\Sites\SiteScope;
use Livewire\Attributes\Locked;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;

final class PageEditorPage extends Page implements RequiresSiteRight
{
    use AuthorizesPage;

    protected static ?string $slug = 'pages/{nodeId}';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPencilSquare;

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'content::filament.page-editor-page';

    #[Locked]
    public string $nodeId = '';

    #[Locked]
    public string $locale = 'ru';

    public static function siteRight(): string
    {
        return 'preview';
    }

    public static function getNavigationGroup(): string
    {
        return self::t('admin.nav.content');
    }

    public function getTitle(): string
    {
        return self::t('admin.pages.actions.edit');
    }

    public function mount(string $nodeId): void
    {
        $this->nodeId = $nodeId;
        $requestedLocale = request()->query('locale');
        if (is_string($requestedLocale) && $requestedLocale !== '') {
            $this->locale = $requestedLocale;
        } elseif (app()->bound(SiteScope::class)) {
            $this->locale = app(SiteScope::class)->locale;
        }
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label(self::t('admin.common.actions.back'))
                ->icon(Heroicon::OutlinedDocumentText)
                ->color('gray')
                ->url(PagesPage::getUrl()),
            Action::make('preview')
                ->label(self::t('admin.pages.actions.preview'))
                ->icon(Heroicon::OutlinedEye)
                ->color('info')
                ->action(fn () => $this->dispatch('content-editor-preview', nodeId: $this->nodeId, locale: $this->locale)),
            Action::make('save')
                ->label(self::t('admin.common.actions.save'))
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('primary')
                ->action(fn () => $this->dispatch('content-editor-save', nodeId: $this->nodeId, locale: $this->locale)),
        ];
    }

    private static function t(string $key): string
    {
        $value = __($key);

        return is_string($value) ? $value : $key;
    }
}
