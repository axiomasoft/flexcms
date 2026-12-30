<?php

declare(strict_types=1);

namespace FlexCMS\Forms\Filament;

use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use FlexCMS\Forms\Filament\Resources\Submissions\ListSubmissions;
use FlexCMS\Forms\Models\Submission;
use FlexCMS\Panels\Concerns\GatesNavigationByFeature;
use FlexCMS\Panels\Concerns\ScopesToActiveScope;
use FlexCMS\Panels\Registries\NavigationRegistry;

final class SubmissionResource extends Resource
{
    use AuthorizesResource, GatesNavigationByFeature, ScopesToActiveScope {
        ScopesToActiveScope::modifyEloquentQuery insteadof AuthorizesResource;
    }

    protected static ?string $model = Submission::class;

    protected static ?string $slug = 'submissions';

    protected static ?string $azguardKey = 'submissions';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static ?int $navigationSort = 12;

    public static function getNavigationGroup(): string
    {
        return NavigationRegistry::GROUP_COMMUNICATIONS;
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')->copyable()->searchable(),
            TextColumn::make('status')->badge(),
            TextColumn::make('created_at')->dateTime(),
        ]);
    }

    /** @return array<string, PageRegistration> */
    public static function getPages(): array
    {
        return [
            'index' => ListSubmissions::route('/'),
        ];
    }
}
