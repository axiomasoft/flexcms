<?php

declare(strict_types=1);

namespace Flex\Content\Filament;

use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Flex\Content\Filament\Resources\Pages\EditPageRecord;
use Flex\Content\Filament\Resources\Pages\ListPages;
use Flex\Content\Models\Document;
use Flex\Panels\Concerns\ScopesToActiveScope;
use Flex\Panels\Registries\NavigationRegistry;

final class PageResource extends Resource
{
    use AuthorizesResource, ScopesToActiveScope {
        ScopesToActiveScope::modifyEloquentQuery insteadof AuthorizesResource;
    }

    #[\Override]
    protected static ?string $model = Document::class;

    #[\Override]
    protected static ?string $slug = 'pages';

    protected static ?string $azguardKey = 'pages';

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    #[\Override]
    protected static ?int $navigationSort = 10;

    public static function getNavigationGroup(): string
    {
        return NavigationRegistry::GROUP_CONTENT;
    }

    public static function getNavigationLabel(): string
    {
        return self::trans('admin.pages.navigation', 'Pages');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('handle')
                ->label('Handle')
                ->required()
                ->maxLength(96),
            Select::make('kind')
                ->label('Kind')
                ->options([
                    'page' => 'Page',
                    'section' => 'Section',
                    'menu' => 'Menu',
                    'global' => 'Global',
                ])
                ->required(),
            TextInput::make('blueprint_key')
                ->label('Blueprint')
                ->maxLength(64),
            Hidden::make('lock_version')
                ->default(1),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('handle')->searchable()->weight('medium'),
                TextColumn::make('kind')->badge(),
                TextColumn::make('blueprint_key')->default('—'),
                TextColumn::make('lock_version')->label('Lock Version')->numeric(),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    /** @return array<string, PageRegistration> */
    public static function getPages(): array
    {
        return [
            'index' => ListPages::route('/'),
            'edit' => EditPageRecord::route('/{record}/edit'),
        ];
    }

    private static function trans(string $key, string $fallback): string
    {
        if (! function_exists('app') || ! app()->bound('translator')) {
            return $fallback;
        }
        $value = __($key);

        return is_string($value) && $value !== $key ? $value : $fallback;
    }
}
