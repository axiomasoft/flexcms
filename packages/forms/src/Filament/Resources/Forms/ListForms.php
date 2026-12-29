<?php

declare(strict_types=1);

namespace FlexCMS\Forms\Filament\Resources\Forms;

use Filament\Resources\Pages\ListRecords;
use FlexCMS\Forms\Filament\FormResource;

final class ListForms extends ListRecords
{
    protected static string $resource = FormResource::class;
}
