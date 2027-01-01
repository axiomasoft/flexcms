<?php

declare(strict_types=1);

namespace Flex\Extensions\Filament\Resources\Extensions;

use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Flex\Extensions\Filament\ExtensionResource;

final class ListExtensions extends Page implements HasTable
{
    use InteractsWithTable;

    #[\Override]
    protected static string $resource = ExtensionResource::class;

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return ExtensionResource::table($table);
    }

    public function getTitle(): string
    {
        return ExtensionResource::getTitleCasePluralModelLabel();
    }
}
