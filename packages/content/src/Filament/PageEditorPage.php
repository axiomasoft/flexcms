<?php

declare(strict_types=1);

namespace FlexCMS\Content\Filament;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use FlexCMS\Sites\Admin\Contracts\RequiresSiteRight;
use FlexCMS\Sites\SiteScope;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Locked;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;
use UnitEnum;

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

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('admin.nav.content');
    }

    public function getTitle(): string|Htmlable
    {
        return __('admin.pages.actions.edit');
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
                ->label(__('admin.common.actions.back'))
                ->icon(Heroicon::OutlinedDocumentText)
                ->color('gray')
                ->url(PagesPage::getUrl()),
            Action::make('preview')
                ->label(__('admin.pages.actions.preview'))
                ->icon(Heroicon::OutlinedEye)
                ->color('info')
                ->action(fn () => $this->dispatch('content-editor-preview', nodeId: $this->nodeId, locale: $this->locale)),
            Action::make('save')
                ->label(__('admin.common.actions.save'))
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('primary')
                ->action(fn () => $this->dispatch('content-editor-save', nodeId: $this->nodeId, locale: $this->locale)),
        ];
    }
}
