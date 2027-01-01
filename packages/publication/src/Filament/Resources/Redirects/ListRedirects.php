<?php

declare(strict_types=1);

namespace Flex\Publication\Filament\Resources\Redirects;

use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Filament\RedirectResource;
use Flex\Publication\Redirects\RedirectManager;

final class ListRedirects extends ListRecords
{
    #[\Override]
    protected static string $resource = RedirectResource::class;

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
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
}
