<?php

declare(strict_types=1);

namespace FlexStore\Core\Filament\Resources\Catalog;

use Filament\Resources\Pages\ListRecords;
use FlexStore\Core\Filament\CatalogResource;

final class ListCatalogLinks extends ListRecords
{
    protected static string $resource = CatalogResource::class;
}
