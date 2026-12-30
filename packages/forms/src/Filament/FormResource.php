<?php

declare(strict_types=1);

namespace FlexCMS\Forms\Filament;

use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use FlexCMS\Forms\Filament\Resources\Forms\ListForms;
use FlexCMS\Forms\Models\Form;
use FlexCMS\Panels\Concerns\GatesNavigationByFeature;
use FlexCMS\Panels\Concerns\ScopesToActiveScope;
use FlexCMS\Panels\Registries\NavigationRegistry;

final class FormResource extends Resource
{
    use AuthorizesResource, GatesNavigationByFeature, ScopesToActiveScope {
        ScopesToActiveScope::modifyEloquentQuery insteadof AuthorizesResource;
    }

    protected static ?string $model = Form::class;

    protected static ?string $slug = 'forms';

    protected static ?string $azguardKey = 'forms';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?int $navigationSort = 11;

    public static function getNavigationGroup(): string
    {
        return NavigationRegistry::GROUP_COMMUNICATIONS;
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('handle')->searchable(),
            TextColumn::make('title')->searchable(),
            TextColumn::make('retention_days')->numeric(),
            IconColumn::make('is_active')->boolean(),
        ]);
    }

    /** @return array<string, PageRegistration> */
    public static function getPages(): array
    {
        return [
            'index' => ListForms::route('/'),
        ];
    }
}
