<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Filament;

use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use FlexCMS\Extensions\Filament\Resources\Extensions\ListExtensions;
use FlexCMS\Extensions\Models\ExtensionPackage;
use FlexCMS\Panels\Registries\NavigationRegistry;

final class ExtensionResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $model = ExtensionPackage::class;

    protected static ?string $slug = 'extensions';

    protected static ?string $azguardKey = 'extensions';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    protected static ?int $navigationSort = 70;

    public static function getNavigationGroup(): string
    {
        return NavigationRegistry::GROUP_SYSTEM;
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('package_id')->label('Package')->searchable()->weight('medium'),
            TextColumn::make('version')->badge(),
            TextColumn::make('kind')->badge(),
            TextColumn::make('status')->badge(),
            TextColumn::make('publisher')->searchable(),
        ]);
    }

    /** @return array<string, PageRegistration> */
    public static function getPages(): array
    {
        return [
            'index' => ListExtensions::route('/'),
        ];
    }
}
