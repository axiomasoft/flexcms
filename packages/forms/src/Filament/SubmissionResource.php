<?php

declare(strict_types=1);

namespace FlexCMS\Forms\Filament;

use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use FlexCMS\Forms\Models\Submission;

final class SubmissionResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $model = Submission::class;

    protected static ?string $slug = 'submissions';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static ?int $navigationSort = 12;

    public static function getNavigationGroup(): string
    {
        $label = __('admin.nav.communication');

        return is_string($label) ? $label : 'Communication';
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')->copyable()->searchable(),
            TextColumn::make('status')->badge(),
            TextColumn::make('created_at')->dateTime(),
        ]);
    }
}
