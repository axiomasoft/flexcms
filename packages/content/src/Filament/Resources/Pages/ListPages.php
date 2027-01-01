<?php

declare(strict_types=1);

namespace Flex\Content\Filament\Resources\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Flex\Content\CreatePage;
use Flex\Content\Filament\PageResource;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Support\Str;

final class ListPages extends ListRecords
{
    #[\Override]
    protected static string $resource = PageResource::class;

    public string $viewMode = 'table';

    public function setViewMode(string $mode): void
    {
        if (in_array($mode, ['tree', 'table'], true)) {
            $this->viewMode = $mode;
        }
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label(self::t('admin.pages.actions.create'))
                ->icon(Heroicon::OutlinedPlus)
                ->modalHeading(self::t('admin.pages.actions.create'))
                ->schema([
                    TextInput::make('title')
                        ->label(self::t('admin.pages.editor.title'))
                        ->required()
                        ->maxLength(200),
                    TextInput::make('slug')
                        ->label(self::t('admin.pages.editor.slug'))
                        ->required()
                        ->maxLength(120),
                    TextInput::make('description')
                        ->label(self::t('admin.pages.editor.seo_description'))
                        ->maxLength(320),
                ])
                ->action(function (array $data): void {
                    $scope = app(ExecutionContext::class);
                    $viewer = app(Principal::class);

                    $nodeId = app(CreatePage::class)->handle($scope, $viewer, static fn (): array => [
                        'operationKey' => (string) Str::uuid(),
                        'locale' => $scope->locale,
                        'title' => is_string($data['title'] ?? null) ? $data['title'] : '',
                        'slug' => is_string($data['slug'] ?? null) ? $data['slug'] : '',
                        'description' => is_string($data['description'] ?? null) ? $data['description'] : '',
                        'index' => true,
                    ]);

                    Notification::make()
                        ->success()
                        ->title(self::t('admin.pages.messages.saved'))
                        ->send();

                    $this->redirect(PageResource::getUrl('edit', ['record' => $nodeId]).'?locale='.rawurlencode($scope->locale));
                }),
        ];
    }

    private static function t(string $key): string
    {
        $value = __($key);

        return is_string($value) ? $value : $key;
    }
}
