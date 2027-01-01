<?php

declare(strict_types=1);

namespace Flex\Forms\Filament;

use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Flex\Forms\Filament\Resources\Submissions\ListSubmissions;
use Flex\Forms\Models\Submission;
use Flex\Panels\Concerns\GatesNavigationByFeature;
use Flex\Panels\Concerns\ScopesToActiveScope;
use Flex\Panels\Registries\NavigationRegistry;

final class SubmissionResource extends Resource
{
    use AuthorizesResource, GatesNavigationByFeature, ScopesToActiveScope {
        ScopesToActiveScope::modifyEloquentQuery insteadof AuthorizesResource;
    }

    #[\Override]
    protected static ?string $model = Submission::class;

    #[\Override]
    protected static ?string $slug = 'submissions';

    protected static ?string $azguardKey = 'form-submissions';

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    #[\Override]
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
