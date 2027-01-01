<?php

declare(strict_types=1);

namespace Flex\Forms\Filament;

use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Flex\Forms\Filament\Resources\Forms\ListForms;
use Flex\Forms\Models\Form;
use Flex\Panels\Concerns\GatesNavigationByFeature;
use Flex\Panels\Concerns\ScopesToActiveScope;
use Flex\Panels\Registries\NavigationRegistry;

final class FormResource extends Resource
{
    use AuthorizesResource, GatesNavigationByFeature, ScopesToActiveScope {
        ScopesToActiveScope::modifyEloquentQuery insteadof AuthorizesResource;
    }

    #[\Override]
    protected static ?string $model = Form::class;

    #[\Override]
    protected static ?string $slug = 'forms';

    protected static ?string $azguardKey = 'forms';

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    #[\Override]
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
