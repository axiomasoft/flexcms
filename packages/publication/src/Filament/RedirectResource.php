<?php

declare(strict_types=1);

namespace Flex\Publication\Filament;

use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Panels\Concerns\ScopesToActiveScope;
use Flex\Publication\Filament\Clusters\PublicationCluster;
use Flex\Publication\Filament\Resources\Redirects\ListRedirects;
use Flex\Publication\Models\Redirect;
use Flex\Publication\Redirects\RedirectManager;

final class RedirectResource extends Resource
{
    use AuthorizesResource, ScopesToActiveScope {
        ScopesToActiveScope::modifyEloquentQuery insteadof AuthorizesResource;
    }

    #[\Override]
    protected static ?string $model = Redirect::class;

    #[\Override]
    protected static ?string $cluster = PublicationCluster::class;

    #[\Override]
    protected static ?string $slug = 'redirects';

    protected static ?string $azguardKey = 'publication.redirects';

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    #[\Override]
    protected static ?int $navigationSort = 20;

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('source_path')->label('Source')->copyable()->searchable(),
                TextColumn::make('target_path')->label('Target')->default('—'),
                TextColumn::make('status_code')->label('Status')->badge(),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->recordActions([
                Action::make('delete')
                    ->label('Delete')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (Redirect $record): void {
                        if (! app()->bound(ExecutionContext::class)) {
                            return;
                        }
                        if ($record->source_path !== '') {
                            app(RedirectManager::class)->remove(app(ExecutionContext::class), $record->source_path);
                            Notification::make()->success()->title('Redirect deleted')->send();
                        }
                    }),
            ]);
    }

    /** @return array<string, PageRegistration> */
    public static function getPages(): array
    {
        return [
            'index' => ListRedirects::route('/'),
        ];
    }
}
