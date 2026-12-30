<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Filament;

use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use FlexCMS\Panels\Concerns\ScopesToActiveScope;
use FlexCMS\Publication\Filament\Clusters\PublicationCluster;
use FlexCMS\Publication\Filament\Resources\Redirects\ListRedirects;
use FlexCMS\Publication\Models\Redirect;

final class RedirectResource extends Resource
{
    use AuthorizesResource, ScopesToActiveScope {
        ScopesToActiveScope::modifyEloquentQuery insteadof AuthorizesResource;
    }

    protected static ?string $model = Redirect::class;

    protected static ?string $cluster = PublicationCluster::class;

    protected static ?string $slug = 'redirects';

    protected static ?string $azguardKey = 'publication.redirects';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?int $navigationSort = 20;

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('source_path')->label('Source')->copyable()->searchable(),
            TextColumn::make('target_path')->label('Target')->default('—'),
            TextColumn::make('status_code')->label('Status')->badge(),
            IconColumn::make('is_active')->label('Active')->boolean(),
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
